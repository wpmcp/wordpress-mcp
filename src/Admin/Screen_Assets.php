<?php

declare(strict_types=1);

namespace WPMCP\Admin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Loads the scripts of the History, Audit Log, Abilities and Redirects
 * screens, each on its own screen only, through admin_enqueue_scripts.
 *
 * Each script is a static file in src/Admin/assets/, beside this class,
 * because the wordpress.org and WooCommerce builds ship src/ and not the
 * top-level assets/ directory. What a script needs from PHP (the AJAX URL,
 * action names and translated strings) is printed before it with
 * wp_add_inline_script() as one window.wpmcp* settings object.
 *
 * Hook names: the History screen is the top-level page, toplevel_page_wpmcp.
 * The others end in _page_<slug>, and WordPress builds their first part from
 * the WPMCP menu title, which carries the Memory pending badge (wpmcp-1_page_
 * while a memory is pending), so the suffix is what is matched, as
 * Connection_Assets does.
 */
final class Screen_Assets
{
    public const HISTORY_HANDLE     = 'wpmcp-history';
    public const AUDIT_LOG_HANDLE   = 'wpmcp-audit-log';
    public const ABILITIES_HANDLE   = 'wpmcp-ability-grid';
    public const SUGGESTIONS_HANDLE = 'wpmcp-redirects';

    /** The History screen's hook name (the WPMCP top-level page). */
    public const HISTORY_HOOK = 'toplevel_page_wpmcp';

    /**
     * admin_enqueue_scripts.
     *
     * @param mixed $hook_suffix The screen's hook name, as core passes it.
     */
    public static function enqueue(mixed $hook_suffix): void
    {
        $hook_suffix = is_string($hook_suffix) ? $hook_suffix : '';

        if (self::HISTORY_HOOK === $hook_suffix) {
            self::add(self::HISTORY_HANDLE, 'history.js', 'wpmcpHistory', [
                'ajaxUrl'       => admin_url('admin-ajax.php'),
                'restoreAction' => 'wpmcp_restore',
                'sessionAction' => Restore_Controller::SESSION_ACTION,
                'i18n'          => [
                    'restoring' => __('Restoring…', 'wpmcp'),
                    'failed'    => __('The change could not be restored. Reload the page and try again.', 'wpmcp'),
                ],
            ]);
            wp_enqueue_style(self::HISTORY_HANDLE, self::url('history.css'), [], self::version());
            return;
        }

        if (self::is_screen($hook_suffix, Audit_Log_Page::SLUG)) {
            self::add(self::AUDIT_LOG_HANDLE, 'audit-log.js', 'wpmcpAuditLog', [
                'ajaxUrl'       => admin_url('admin-ajax.php'),
                'restoreAction' => 'wpmcp_restore',
                'sessionAction' => Restore_Controller::SESSION_ACTION,
                'i18n'          => Audit_Log_Page::script_strings(),
            ]);
            return;
        }

        if (self::is_screen($hook_suffix, Ability_Grid_Page::SLUG)) {
            self::add(self::ABILITIES_HANDLE, 'ability-grid.js', 'wpmcpAbilityGrid', [
                'i18n' => Ability_Grid_Page::script_strings(),
            ]);
            return;
        }

        if (self::is_screen($hook_suffix, Redirects_Page::SLUG)) {
            self::add(self::SUGGESTIONS_HANDLE, 'redirects.js', 'wpmcpRedirects', [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'action'  => Redirect_Suggestion_Controller::ACTION,
            ]);
        }
    }

    /** The URL of a file in src/Admin/assets/. */
    public static function url(string $file): string
    {
        return plugins_url('assets/' . $file, __FILE__);
    }

    /** The version string assets are cache-busted with, or false for core's. */
    public static function version(): string|false
    {
        $version = defined('WPMCP_VERSION') ? constant('WPMCP_VERSION') : '';

        return is_string($version) && '' !== $version ? $version : false;
    }

    private static function is_screen(string $hook_suffix, string $slug): bool
    {
        return str_ends_with($hook_suffix, '_page_' . $slug);
    }

    /**
     * @param non-empty-string     $handle
     * @param array<string, mixed> $settings
     */
    private static function add(string $handle, string $file, string $global, array $settings): void
    {
        wp_enqueue_script($handle, self::url($file), [], self::version(), true);
        wp_add_inline_script($handle, 'window.' . $global . ' = ' . wp_json_encode($settings) . ';', 'before');
    }
}
