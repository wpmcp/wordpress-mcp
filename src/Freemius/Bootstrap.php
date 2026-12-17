<?php

namespace WPMCP\Freemius;

if (! defined('ABSPATH')) {
    exit;
}

class Bootstrap
{
    /**
     * Length of the public Pro trial, in days. It matches the Pro plan's
     * trial_period on Freemius; the plan stays the authority at checkout.
     */
    public const TRIAL_DAYS = 14;

    /**
     * Test seam: forced SDK start.php path. Subject to the same existence
     * check as the real candidates, so pointing it at a missing file
     * simulates an SDK-less install. Guarded by WPMCP_TESTING.
     */
    private static ?string $sdk_path_override = null;

    /**
     * Test seam: forced Freemius instance (object), forced-absent (false),
     * or unset (null = use the real accessor). Guarded by WPMCP_TESTING.
     */
    private static object|false|null $fs_override = null;

    public static function set_sdk_path_for_tests(?string $path): void
    {
        if (! defined('WPMCP_TESTING') || ! WPMCP_TESTING) {
            return;
        }
        self::$sdk_path_override = $path;
    }

    public static function set_fs_for_tests(object|false|null $fs): void
    {
        if (! defined('WPMCP_TESTING') || ! WPMCP_TESTING) {
            return;
        }
        self::$fs_override = $fs;
    }

    /**
     * fs_dynamic_init() configuration array, per Freemius SDK conventions.
     *
     * Kept as a pure static method (no SDK dependency) so it is testable
     * without requiring the Freemius SDK to be present.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'id'                  => WPMCP_FS_ID,
            'slug'                => 'wpmcp',
            'type'                => 'plugin',
            'public_key'          => WPMCP_FS_PUBLIC_KEY,
            'is_premium'          => self::is_premium_build(),
            'has_premium_version' => true,
            // The folder the licensing service installs and updates Pro in:
            // its product's premium slug, which every Freemius download of
            // the premium package unpacks to. The SDK uses it to find an
            // installed Pro copy from the free code and as the folder of its
            // one-click Pro install. The premium zip we build is rooted at
            // wpmcp-pro/, but Freemius renames that root on delivery.
            'premium_slug'        => 'wpmcp-premium',
            'premium_suffix'      => 'Pro',
            'has_addons'          => false,
            'has_paid_plans'      => true,
            // The Pro plan's free trial, offered to every free install:
            // TRIAL_DAYS days, no payment method. The SDK uses it for its
            // trial notice before the install is connected; once connected
            // it reads the plan's own trial terms from Freemius instead.
            'trial'               => [
                'days'               => self::TRIAL_DAYS,
                'is_require_payment' => false,
            ],
            // wp.org guideline 7: consent must be an explicit, default-off
            // opt-in. anonymous_mode would suppress the SDK's stock opt-in
            // screen and decide on the user's behalf, so it stays false and
            // the SDK ships its default-off connect screen. Nothing is
            // transmitted before the user affirmatively opts in.
            //
            // Scope note: the wp.org directory build carries no SDK at all
            // (scripts/flavors/wporg/strip.php removes src/Freemius and
            // build-wporg-release.sh composer-removes freemius/wordpress-sdk,
            // with build gates that fail on either surviving). This file only
            // governs the self-hosted zip, where the same consent posture is
            // applied deliberately rather than because a guideline forces it.
            'is_live'             => true,
            'anonymous_mode'      => false,
            // Pinned rather than left to the SDK's own default: the Skip link
            // on the connect screen is what makes the opt-in declinable, and
            // readme.txt documents it, so the value it depends on is stated
            // here instead of inherited.
            'enable_anonymous'    => true,
            'menu'                => [
                // Nest Freemius pages under the existing top-level wpmcp admin menu.
                'slug'    => 'wpmcp',
                'account' => true,
                'support' => false,
                // Required because the slug above IS the plugin's own
                // top-level menu (Plugin::register_admin_menu). In activation
                // mode the SDK's override_plugin_menu_with_activation() calls
                // FS_Admin_Menu_Manager::remove_menu_item(), which does
                // remove_all_actions() on the top-level hook plus
                // remove_all_submenu_items(). Freemius hooks admin_menu at
                // WP_FS__LOWEST_PRIORITY, after our priority-10 registration,
                // so the takeover always wins. override_exact confines it to
                // the activation URL. That URL is admin.php?page=wpmcp, which
                // is the History page (the top-level entry and its first
                // submenu), so History is the one screen the connect page
                // replaces until the opt-in is answered or skipped. Audit Log,
                // Handshake, Connection, Abilities, Redirects, Skills and
                // Memory stay reachable from every admin screen meanwhile.
                'override_exact' => true,
            ],
        ];
    }

    /**
     * Whether this copy is the premium zip: wpmcp.php defines
     * WPMCP_PREMIUM_BUILD from the .wpmcp-pro marker that only that zip
     * carries.
     */
    public static function is_premium_build(): bool
    {
        $defined = defined('WPMCP_PREMIUM_BUILD');

        return self::premium_flag($defined, $defined ? constant('WPMCP_PREMIUM_BUILD') : null);
    }

    /**
     * True only for a defined constant whose value is exactly true.
     *
     * @param bool  $defined Whether WPMCP_PREMIUM_BUILD is defined.
     * @param mixed $value   Its value, or null when it is not.
     */
    public static function premium_flag(bool $defined, mixed $value): bool
    {
        return $defined && true === $value;
    }

    /**
     * True when live Freemius credentials are wired into the plugin file.
     * With placeholders (0 / '') the whole integration stays inert.
     */
    public static function credentials_present(): bool
    {
        return defined('WPMCP_FS_ID') && WPMCP_FS_ID > 0
            && defined('WPMCP_FS_PUBLIC_KEY') && '' !== WPMCP_FS_PUBLIC_KEY;
    }

    /**
     * Resolve the SDK entry point, preferring the composer-vendored location
     * (freemius/wordpress-sdk) with the original manually-vendored path kept
     * as a fallback. Null when no SDK is installed (dev/CI safety).
     */
    public static function locate_sdk(): ?string
    {
        if (null !== self::$sdk_path_override) {
            return file_exists(self::$sdk_path_override) ? self::$sdk_path_override : null;
        }

        $candidates = [
            WPMCP_DIR . 'vendor/freemius/wordpress-sdk/start.php',
            WPMCP_DIR . 'vendor/freemius/start.php',
        ];
        foreach ($candidates as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Single guard for init(): live credentials AND an installed SDK.
     */
    public static function should_load(): bool
    {
        return self::credentials_present() && null !== self::locate_sdk();
    }

    /**
     * The Freemius instance for this plugin, or null when the SDK is not
     * loaded. This is the accessor the rest of the codebase (Pro\Gate)
     * uses; the global wpmcp_fs() stays as the SDK-conventional alias.
     */
    public static function fs(): ?object
    {
        if (null !== self::$fs_override) {
            return false === self::$fs_override ? null : self::$fs_override;
        }

        return function_exists('wpmcp_fs') ? wpmcp_fs() : null;
    }

    /**
     * Whether the SDK may redirect to the WPMCP screen after activation.
     *
     * The SDK runs that redirect on the first admin-context load after
     * activation. Under WP-CLI that load is a command such as `wp plugin list`:
     * the redirect sent a status header and exited before the command ran, so
     * it printed nothing and exited 0 (wordpress-mcp#1459). Under CLI the
     * redirect is skipped, and the "just activated" hint, which the SDK deletes
     * before it asks this filter, is set again with the SDK's own key and
     * lifetime so the next wp-admin load in a browser still lands on WPMCP.
     *
     * @param bool $redirect The SDK's value (true by default).
     * @param bool $cli      Whether this request is a WP-CLI process.
     */
    public static function redirect_on_activation(bool $redirect, bool $cli): bool
    {
        if (! $cli) {
            return $redirect;
        }

        if ($redirect) {
            set_transient('fs_plugin_wpmcp_activated', true, 60);
        }

        return false;
    }

    public static function init(): void
    {
        // Exactly once: the global accessor existing means the SDK is live.
        if (function_exists('wpmcp_fs')) {
            return;
        }

        // Inert without live credentials or without the SDK on disk
        // (dev/CI checkouts without vendor/, uninstall on stripped installs).
        // The resolved path is captured once so the require below can never
        // race a re-resolution to null.
        $start = self::credentials_present() ? self::locate_sdk() : null;
        if (null === $start) {
            return;
        }

        // The composer files-autoload includes start.php the moment
        // vendor/autoload.php loads. If that happened before WordPress was
        // up (test harness, WP-CLI package context), start.php hit its
        // ABSPATH guard and no-oped while still being marked as included,
        // so require_once would silently skip it here. A plain require,
        // guarded on the function the SDK defines, is both idempotent and
        // correct: when start.php already ran for real, the guard skips.
        if (! function_exists('fs_dynamic_init')) {
            require $start;
        }

        // Fail inert, never fatal: if the SDK deferred to another copy or
        // still did not expose its entry point, skip licensing entirely.
        if (! function_exists('fs_dynamic_init')) {
            return;
        }

        // The accessor must live in the GLOBAL namespace (Freemius SDK
        // convention), so it is declared in a dedicated non-namespaced file.
        require_once __DIR__ . '/wpmcp-fs.php';

        // Before the instance exists: a staging copy resolves as a temporary
        // duplicate and keeps Pro without using a licence site.
        Staging_Copy::boot();

        wpmcp_fs();

        // Pro history depth: decided once WordPress is up, because the
        // licence state is only known after the SDK has initialised.
        add_action('init', [\WPMCP\Pro\Snapshot_History::class, 'register']);

        // Pin the connect-screen icon to a shipped asset (scripts/build-release.sh
        // stages assets/ and gates on this path). Left unset, the SDK's
        // get_local_icon_url() finds no local icon, and on localhost installs
        // falls through to fetch_remote_icon_url() (and plugins_api) while
        // rendering the opt-in screen: an outbound request made before the user
        // has consented to anything, which is exactly what readme.txt says does
        // not happen. Returning a path short-circuits that whole branch.
        wpmcp_fs()->add_filter('plugin_icon', static fn () => WPMCP_DIR . 'assets/wpmcp-icon.svg');

        // No activation redirect inside a WP-CLI process: see redirect_on_activation().
        $add_filter = [ self::fs(), 'add_filter' ];
        if (is_callable($add_filter)) {
            $add_filter(
                'redirect_on_activation',
                static fn ($redirect): bool => self::redirect_on_activation((bool) $redirect, defined('WP_CLI') && WP_CLI)
            );
        }

        // The WPMCP look for the connect screen and its resend-key dialog
        // (presentation only; see Connect_Screen).
        Connect_Screen::register();

        // The SDK's Contact Us link doubles wp-admin in its parent_url; see
        // Contact_Link_Fix for the cause and the scoped correction.
        Contact_Link_Fix::register();

        // Guard: only wire uninstall cleanup if our uninstaller exists.
        if (class_exists(\WPMCP\Uninstaller::class) && method_exists(\WPMCP\Uninstaller::class, 'uninstall')) {
            wpmcp_fs()->add_action('after_uninstall', [\WPMCP\Uninstaller::class, 'uninstall']);
        }
    }
}
