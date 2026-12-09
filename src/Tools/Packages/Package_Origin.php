<?php

declare(strict_types=1);

namespace WPMCP\Tools\Packages;

use WPMCP\MCP\Opt_In_Required;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Which plugins and themes WPMCP itself installed (wpmcp-pro#370).
 *
 * The install-activation opt-in (wpmcp_enable_install_activation,
 * wpmcp-pro#351) used to gate only install-plugin's and install-theme's
 * activate:true. An AI could install with one call and activate with a
 * second, so the opt-in was a one-call check. Now install-plugin and
 * install-theme record what they put on disk, and while the opt-in is off
 * activate-plugin and switch-theme refuse anything recorded here with
 * opt_in_required. A plugin or theme a person installed (wp-admin, WP-CLI,
 * an upload) has no record and activates as before, subject to
 * Code_Exec_Plugins.
 *
 * One network option per package, keyed by the plugin directory (the file
 * for a single-file plugin) or the theme directory, so two installs never
 * race on one row. A record has no time limit: it goes only when that
 * plugin or theme is deleted (deleted_plugin, deleted_theme), by any means.
 * The prefix is locked against the generic option tools (Option_Guard), so
 * an AI cannot erase a record to get around the opt-in.
 */
final class Package_Origin
{
    public const PREFIX = 'wpmcp_pkg_origin_';

    public static function register(): void
    {
        add_action('deleted_plugin', [ self::class, 'forget_plugin' ], 10, 2);
        add_action('deleted_theme', [ self::class, 'forget_theme' ], 10, 2);
    }

    /** Record a plugin install-plugin just installed. */
    public static function record_plugin(string $plugin_file, string $tool): void
    {
        self::record('plugin', self::plugin_key($plugin_file), $plugin_file, $tool);
    }

    /** Record a theme install-theme just installed. */
    public static function record_theme(string $stylesheet, string $tool): void
    {
        self::record('theme', $stylesheet, $stylesheet, $tool);
    }

    /**
     * The record of a plugin WPMCP installed, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function plugin(string $plugin_file): ?array
    {
        return self::find('plugin', self::plugin_key($plugin_file));
    }

    /**
     * The record of a theme WPMCP installed, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function theme(string $stylesheet): ?array
    {
        return self::find('theme', $stylesheet);
    }

    /**
     * Refuse activating a plugin WPMCP installed while the install-activation
     * opt-in is off.
     *
     * @throws Opt_In_Required
     */
    public static function assert_plugin_activation_allowed(string $plugin_file): void
    {
        if (Install_Plugin::activation_enabled() || null === self::plugin($plugin_file)) {
            return;
        }
        throw self::refusal(sprintf('Activating "%s" is refused: WPMCP installed it, and activating what WPMCP installs is off.', esc_html($plugin_file)));
    }

    /**
     * Refuse switching to a theme WPMCP installed, or to a child of one,
     * while the install-activation opt-in is off.
     *
     * @throws Opt_In_Required
     */
    public static function assert_theme_activation_allowed(string $stylesheet): void
    {
        if (Install_Plugin::activation_enabled()) {
            return;
        }
        $template = wp_get_theme($stylesheet)->get_template();
        foreach (array_unique([ $stylesheet, $template ]) as $theme) {
            if ('' !== $theme && null !== self::theme($theme)) {
                throw self::refusal(sprintf('Switching to "%s" is refused: WPMCP installed %s, and activating what WPMCP installs is off.', esc_html($stylesheet), $theme === $stylesheet ? 'it' : esc_html('its parent theme "' . $theme . '"')));
            }
        }
    }

    /**
     * deleted_plugin: the record goes with the plugin.
     *
     * @param mixed $plugin_file
     * @param mixed $deleted
     */
    public static function forget_plugin($plugin_file, $deleted = true): void
    {
        if (true === (bool) $deleted && is_string($plugin_file) && '' !== $plugin_file) {
            delete_site_option(self::option('plugin', self::plugin_key($plugin_file)));
        }
    }

    /**
     * deleted_theme: the record goes with the theme.
     *
     * @param mixed $stylesheet
     * @param mixed $deleted
     */
    public static function forget_theme($stylesheet, $deleted = true): void
    {
        if (true === (bool) $deleted && is_string($stylesheet) && '' !== $stylesheet) {
            delete_site_option(self::option('theme', $stylesheet));
        }
    }

    private static function refusal(string $message): Opt_In_Required
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped names in a plugin literal.
        return new Opt_In_Required(
            $message . ' Nothing was activated. A person can review it and activate it in wp-admin.',
            Install_Plugin::ACTIVATION_OPT_IN,
            '',
            'Activation runs the package\'s code and activation hook at once, and an undo cannot take back what that code did.'
        );
    }

    private static function record(string $kind, string $key, string $name, string $tool): void
    {
        update_site_option(self::option($kind, $key), [
            'kind'         => $kind,
            'name'         => $name,
            'tool'         => $tool,
            'install_id'   => wp_generate_uuid4(),
            'installed_at' => time(),
            'user_id'      => get_current_user_id(),
        ]);
    }

    /** @return array<string, mixed>|null */
    private static function find(string $kind, string $key): ?array
    {
        $record = get_site_option(self::option($kind, $key), null);

        return is_array($record) ? $record : null;
    }

    private static function option(string $kind, string $key): string
    {
        return self::PREFIX . md5($kind . ':' . $key);
    }

    /** The plugin directory, or the file of a single-file plugin. */
    private static function plugin_key(string $plugin_file): string
    {
        $dir = dirname($plugin_file);

        return '.' === $dir ? $plugin_file : $dir;
    }
}
