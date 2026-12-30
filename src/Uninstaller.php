<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.

namespace WPMCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Uninstall (issues #468, #480): leave no plugin cron event on any site and,
 * when the owner opted in, none of the plugin's data either.
 *
 * Two entry points, one per kind of build, because WordPress runs a plugin's
 * uninstall.php INSTEAD of a registered uninstall hook:
 *
 *  - the directory builds (wp.org, WooCommerce) ship uninstall.php, which
 *    loads this file, Cron_Registry and Data_Registry directly (no
 *    autoloader) and calls uninstall();
 *  - the self-hosted build ships no uninstall.php, so the licensing SDK's
 *    own uninstall hook still runs, and that build's licensing bootstrap
 *    attaches uninstall() to the SDK's after_uninstall action.
 *
 * So this class may only use WordPress core, Cron_Registry, Data_Registry and
 * src/flavor-guard.php (which both entry points load).
 *
 * Data is kept by default. With Data_Registry::delete_on_uninstall() on, the
 * stores Data_Registry lists are removed on every site of a network:
 * tables, options and transients, user meta, network options, the
 * Application Passwords the Connection screen issued, and WPMCP's own
 * directories. Directory removal is confined to the registered names
 * directly under the resolved uploads or wp-content directory and never
 * follows a symlink: a link is removed as a link, its target is left alone.
 *
 * Transients are found by their rows. With a persistent object cache (Redis,
 * Memcached) a transient has no row, so every WPMCP transient whose name can
 * be worked out from WPMCP's own stored data is also deleted through the
 * transient API, which removes it from the cache (wpmcp-pro#292):
 *
 *  - the fixed names in TRANSIENTS and SITE_TRANSIENTS;
 *  - the Elementor widget schema cache, for every name the cache listed when
 *    it wrote an entry and every custom widget spec (Elementor is never
 *    loaded or asked: it may be inactive, missing or half started);
 *  - the personal data exporter and eraser caches (IP addresses, Amelia
 *    customer ids) for every email address in core's privacy requests;
 *  - the abandoned-plugin and vulnerability lookups, for the installed
 *    core version, plugins and themes.
 *
 * The rest are keyed by a URL, a client, a user or a random token that
 * nothing stored lists, and hold nothing sensitive; Transients caps every
 * new one at a week, and the rate limiter's counters live one rate limit
 * window. Entries an older version wrote under a name that cannot be
 * worked out keep the lifetime they were written with. Uninstall never
 * flushes the object cache or a cache group: other plugins share it.
 */
class Uninstaller
{
    /** The Connection screen's ledger of issued Application Passwords (Connection_Page::OPTION). */
    private const APP_PASSWORDS_OPTION = 'wpmcp_connection_passwords';

    /**
     * Transients with a fixed name, by value (this file loads without an
     * autoloader). tests/free/Uninstall/TransientLifetimeGuardTest checks the
     * list against every fixed name src/ sets, and pins Pro's by value.
     */
    public const TRANSIENTS = [
        'wpmcp_announcements',
        'wpmcp_cloud_refresh_retry',
        'wpmcp_image_optimizer_scan',
        'wpmcp_oauth_gc_throttle',
        'wpmcp_pro_pricing',
        'wpmcp_site_health_last',
        'wpmcp_snapshot_storage_bytes',
        'wpmcp_updraftplus_run_lock',
    ];

    /** Site transients with a fixed name. */
    public const SITE_TRANSIENTS = [
        'wpmcp_backwpup_run_lock',
        'wpmcp_github_release',
    ];

    /** Widget_Schema_Cache::PREFIX, followed by md5(widget name). */
    public const WIDGET_SCHEMA_PREFIX = 'wpmcp_wschema_';

    /** Widget_Schema_Cache::NAMES_OPTION: the widget names the cache wrote entries for. */
    public const WIDGET_SCHEMA_NAMES_OPTION = 'wpmcp_widget_schema_names';

    /** Personal_Data::IPS_PREFIX and Amelia_Customers::IDS_PREFIX, each followed by md5(lowercased email). */
    public const PRIVACY_EMAIL_PREFIXES = [ 'wpmcp_privacy_ips_', 'wpmcp_privacy_amelia_ids_' ];

    /** Widget_Spec_Store::POST_TYPE: a custom widget's name is its post_name. */
    public const WIDGET_SPEC_POST_TYPE = 'wpmcp_widget';

    /** Vulnerability_Lookup::CACHE_PREFIX and API: a lookup is cached under PREFIX . md5(API . type/key/). */
    public const VULNERABILITY_PREFIX = 'wpmcp_vuln_';
    public const VULNERABILITY_API    = 'https://www.wpvulnerability.net/';

    /** Software_Audit::ABANDONED_CACHE_PREFIX, followed by md5(plugin slug). */
    public const ABANDONED_PLUGIN_PREFIX = 'wpmcp_sec_abandoned_';

    private static ?string $content_dir_for_tests = null;

    public static function uninstall(): void
    {
        // Another WPMCP build installed on this site shares every option,
        // table and cron hook with this one, so removing this copy must leave
        // them for it. The guard is loaded by every main file and by
        // uninstall.php; without it (a test calling this directly) there is
        // no other build to protect.
        if (function_exists('wpmcp_other_build_installed') && wpmcp_other_build_installed(dirname(__DIR__))) {
            return;
        }

        // Read before anything is deleted: the setting is one of the stores.
        $delete = Data_Registry::delete_on_uninstall();

        Cron_Registry::for_each_site(true, [ Cron_Registry::class, 'clear_all' ]);

        if ($delete) {
            if (wp_using_ext_object_cache()) {
                foreach (self::SITE_TRANSIENTS as $transient) {
                    delete_site_transient($transient);
                }
            }
            Cron_Registry::for_each_site(true, [ self::class, 'delete_site_data' ]);
            self::delete_shared_data();
        }
    }

    /** Everything WPMCP keeps for the current site. */
    public static function delete_site_data(): void
    {
        global $wpdb;

        self::revoke_application_passwords();
        self::delete_cached_transients();

        foreach (Data_Registry::tables() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall with "delete all data" on: drops WPMCP's own tables, named in Data_Registry and bound with %i.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table));
        }

        foreach (self::matching($wpdb->options, 'option_name', Data_Registry::OPTION_PREFIXES) as $option) {
            delete_option($option);
        }
        foreach (Data_Registry::module_options() as $option) {
            delete_option($option);
        }

        $uploads = wp_upload_dir(null, false);
        if (empty($uploads['error']) && ! empty($uploads['basedir'])) {
            foreach (Data_Registry::UPLOADS_DIRS as $dir) {
                self::delete_owned_dir((string) $uploads['basedir'], $dir);
            }
        }

        // Archives kept outside uploads with WPMCP_BACKUP_DIR (issue #846),
        // laid out as Site_Backup_Dir does it.
        $backup_base = self::backup_dir_base();
        if (null !== $backup_base) {
            $site = (! is_multisite() || is_main_site()) ? '' : '/sites/' . (int) get_current_blog_id();
            self::delete_owned_dir($backup_base . $site, 'wpmcp-site-backups');
        }

        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /** What every site of a network shares: user meta, network options, wp-content directories. */
    public static function delete_shared_data(): void
    {
        global $wpdb;

        foreach (self::matching($wpdb->usermeta, 'meta_key', Data_Registry::USER_META_PREFIXES) as $key) {
            delete_metadata('user', 0, $key, '', true);
        }
        foreach (Data_Registry::module_user_meta() as $key) {
            delete_metadata('user', 0, $key, '', true);
        }

        if (is_multisite()) {
            foreach (self::matching($wpdb->sitemeta, 'meta_key', Data_Registry::SITE_META_PREFIXES, 'site_id') as [ $network_id, $key ]) {
                delete_network_option((int) $network_id, $key);
            }
        }

        // WP_CONTENT_DIR is always defined once WordPress has loaded
        // (wp_initial_constants()), and uninstall runs inside WordPress.
        $content = self::$content_dir_for_tests ?? WP_CONTENT_DIR;
        foreach (Data_Registry::CONTENT_DIRS as $dir) {
            self::delete_owned_dir($content, $dir);
        }
    }

    /**
     * Remove $base/$name and everything in it, when $name is a registered
     * WPMCP directory sitting directly in $base. A symlink, at the top or
     * anywhere inside, is unlinked and never followed. Returns whether the
     * directory was there and is now gone.
     */
    public static function delete_owned_dir(string $base, string $name): bool
    {
        $registered = array_merge(Data_Registry::UPLOADS_DIRS, Data_Registry::CONTENT_DIRS);
        if (! in_array($name, $registered, true)) {
            return false;
        }

        $real_base = realpath($base);
        if (false === $real_base || ! is_dir($real_base)) {
            return false;
        }

        $path = $real_base . DIRECTORY_SEPARATOR . $name;
        if (is_link($path)) {
            return self::fs()->delete($path, false, 'f');
        }
        if (! is_dir($path) || realpath($path) !== $path) {
            return false;
        }

        self::delete_tree($path);

        return ! file_exists($path);
    }

    /** @var array{0: bool, 1: mixed}|null */
    private static ?array $backup_dir_for_tests = null;

    /** WPMCP_BACKUP_DIR as a folder path, or null when unset or not a string. */
    private static function backup_dir_base(): ?string
    {
        [ $defined, $value ] = self::$backup_dir_for_tests
            ?? (defined(Data_Registry::BACKUP_DIR_CONSTANT) ? [ true, constant(Data_Registry::BACKUP_DIR_CONSTANT) ] : [ false, null ]);
        if (! $defined || ! is_string($value) || '' === trim($value)) {
            return null;
        }

        return rtrim(str_replace('\\', '/', trim($value)), '/');
    }

    /** Test seam: behave as if WPMCP_BACKUP_DIR were (or were not) defined. */
    public static function set_backup_dir_for_tests(?array $defined_value): void
    {
        self::$backup_dir_for_tests = $defined_value;
    }

    /** Test seam: the wp-content directory uninstall cleans. */
    public static function set_content_dir_for_tests(?string $dir): void
    {
        self::$content_dir_for_tests = $dir;
    }

    /**
     * This site's WPMCP transients that a persistent object cache holds,
     * by every name that can be worked out (see the class comment). Without
     * a persistent cache every transient has a row, which delete_site_data()
     * removes by prefix, so this does nothing.
     */
    private static function delete_cached_transients(): void
    {
        if (! wp_using_ext_object_cache()) {
            return;
        }

        $names = self::TRANSIENTS;
        foreach (self::widget_names() as $widget) {
            $names[] = self::WIDGET_SCHEMA_PREFIX . md5($widget);
        }
        foreach (self::privacy_request_emails() as $email) {
            foreach (self::PRIVACY_EMAIL_PREFIXES as $prefix) {
                $names[] = $prefix . md5($email);
            }
        }
        foreach (self::plugin_files() as $file) {
            $slug = strtok($file, '/');
            if (false !== $slug) {
                $names[] = self::ABANDONED_PLUGIN_PREFIX . md5($slug);
            }
        }
        foreach (self::vulnerability_lookups() as [ $type, $key ]) {
            $names[] = self::VULNERABILITY_PREFIX . md5(self::VULNERABILITY_API . $type . '/' . rawurlencode($key) . '/');
        }
        foreach (array_unique($names) as $name) {
            delete_transient($name);
        }
    }

    /**
     * Every widget name the schema cache can hold an entry for, from WPMCP's
     * own data only: the names it listed as it wrote, and the custom widget
     * specs.
     *
     * @return list<string>
     */
    private static function widget_names(): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $listed = get_option(self::WIDGET_SCHEMA_NAMES_OPTION, []);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: the names of WPMCP's own widget spec posts, whatever their status; nothing to cache.
        $specs = $wpdb->get_col($wpdb->prepare('SELECT post_name FROM %i WHERE post_type = %s', $wpdb->posts, self::WIDGET_SPEC_POST_TYPE));

        return self::strings(array_merge(is_array($listed) ? $listed : [], $specs));
    }

    /**
     * The email address of every privacy request core keeps (post type
     * user_request, the address in post_title), lowercased and trimmed as
     * the personal data caches key them.
     *
     * @return list<string>
     */
    private static function privacy_request_emails(): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall: every privacy request's address, whatever its status; nothing to cache.
        $emails = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT post_title FROM %i WHERE post_type = %s', $wpdb->posts, 'user_request'));

        return self::strings(array_map(static fn (?string $email): string => strtolower(trim((string) $email)), $emails));
    }

    /**
     * Distinct non-empty strings.
     *
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            if (is_scalar($value) && '' !== (string) $value) {
                $out[] = (string) $value;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Every installed plugin's file, relative to the plugins directory.
     *
     * @return list<string>
     */
    private static function plugin_files(): array
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        return array_map('strval', array_keys(get_plugins()));
    }

    /**
     * [type, key] of every lookup Vulnerability_Audit makes for what is
     * installed: core by version, plugins and themes by slug.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function vulnerability_lookups(): array
    {
        $lookups = [ [ 'core', get_bloginfo('version') ] ];
        foreach (self::plugin_files() as $file) {
            $dir       = dirname($file);
            $lookups[] = [ 'plugin', '.' === $dir ? basename($file, '.php') : $dir ];
        }
        foreach (array_keys(wp_get_themes()) as $stylesheet) {
            $lookups[] = [ 'theme', (string) $stylesheet ];
        }

        return $lookups;
    }

    /** Revoke every Application Password the Connection screen issued on this site. */
    private static function revoke_application_passwords(): void
    {
        if (! class_exists('WP_Application_Passwords')) {
            return;
        }
        foreach ((array) get_option(self::APP_PASSWORDS_OPTION, []) as $record) {
            if (is_array($record) && ! empty($record['uuid']) && ! empty($record['user_id'])) {
                \WP_Application_Passwords::delete_application_password((int) $record['user_id'], (string) $record['uuid']);
            }
        }
    }

    /**
     * Distinct values of $column in $table that start with any of $prefixes,
     * or [$extra, value] pairs when $extra names a second column.
     */
    private static function matching(string $table, string $column, array $prefixes, string $extra = ''): array
    {
        global $wpdb;

        $where = implode(' OR ', array_fill(0, count($prefixes), '%i LIKE %s'));
        $args  = [];
        foreach ($prefixes as $prefix) {
            $args[] = $column;
            $args[] = $wpdb->esc_like($prefix) . '%';
        }

        if ('' === $extra) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Uninstall: lists WPMCP's own keys by registered prefix; $where is only %i/%s placeholders bound below.
            return array_values(array_unique((array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT %i FROM %i WHERE $where", $column, $table, ...$args))));
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Uninstall: lists WPMCP's own keys by registered prefix; $where is only %i/%s placeholders bound below.
        return (array) $wpdb->get_results($wpdb->prepare("SELECT DISTINCT %i, %i FROM %i WHERE $where", $extra, $column, $table, ...$args), ARRAY_N);
    }

    /** Depth-first removal that unlinks symlinks instead of descending into them. */
    private static function delete_tree(string $dir): void
    {
        $fs = self::fs();
        foreach (array_diff((array) scandir($dir), [ '.', '..' ]) as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || ! is_dir($path)) {
                $fs->delete($path, false, 'f');
            } else {
                self::delete_tree($path);
            }
        }
        $fs->rmdir($dir, false);
    }

    /**
     * The direct filesystem transport: Plugin Check rejects unlink() and
     * rmdir(), and uninstall cannot prompt for FTP credentials.
     */
    private static function fs(): \WP_Filesystem_Direct
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

        return new \WP_Filesystem_Direct(null);
    }
}
