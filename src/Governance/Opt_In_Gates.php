<?php

namespace WPMCP\Governance;

use WPMCP\MCP\Ability;
use WPMCP\Plugin;
use WPMCP\Tools\Bridge\Bridge_Guard;
use WPMCP\Tools\Cli\Wp_Cli_Guard;
use WPMCP\Tools\Code\Php_Snippet_Guard;
use WPMCP\Tools\CustomCode\Custom_Js_Guard;
use WPMCP\Tools\Database\Insert_Row;
use WPMCP\Tools\Filesystem\Write_File;
use WPMCP\Tools\Migration\Migration_Guard;
use WPMCP\Tools\Packages\Delete_Plugin;
use WPMCP\Tools\Packages\Delete_Theme;
use WPMCP\Tools\Packages\Package_Guard;
use WPMCP\Tools\Packages\Update_Plugin;
use WPMCP\Tools\Packages\Update_Theme;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only view of the default-off execution opt-in gates (issue #78).
 *
 * The RCE-class / destructive ability groups - exec (WP-CLI, PHP snippets),
 * database writes, and filesystem writes - each guard their own execution
 * behind a default-false opt-in filter checked inside the tool
 * (wpmcp_allow_wp_cli, wpmcp_allow_php_exec, wpmcp_enable_db_writes,
 * wpmcp_enable_fs_writes). Those filters ARE the master gates and this class
 * does not touch them: it only maps ability names to the owning tool's own
 * is_enabled() check so the ability grid can (a) mark these rows with a
 * distinct warning and (b) REFUSE to write an enabling governance toggle
 * while the gate is closed - the grid must never become a UI that appears
 * to open a gate only code can open.
 */
class Opt_In_Gates
{
    /**
     * Opt-in filter => the owning tool's own gate check, so the single
     * source of truth for "is this gate open?" stays in the tool. Which
     * abilities a gate covers is not listed here: each gated ability
     * declares its filter in requires['opt_in'] (wordpress-mcp#1673), and a
     * filter named here makes that opt-in one of these default-off
     * dangerous gates. An opt_in filter not named here is a plain opt-in
     * (Availability::explain() reads it straight from the filter).
     *
     * What each gate covers, and what it deliberately leaves out: the WP-CLI
     * gate covers run-wp-cli and the async dispatch-cli-job (same executor,
     * same guard chain), not its poll/list/cancel siblings; the PHP gate
     * covers run-php-snippet and activate-php-snippet (an active snippet is
     * one step from execution), not the snippet CRUD; the JS gate covers
     * add-custom-js and create-code-snippet (raw markup printed on every
     * page), not add-scoped-css; the ability bridge gate covers all three
     * bridge tools, discovery included, since it closes the whole surface.
     * Marking a sibling that only reads or reduces would blunt the warning.
     *
     * @return array<string, callable(): bool>
     */
    private static function checks(): array
    {
        return [
            'wpmcp_allow_wp_cli' => [Wp_Cli_Guard::class, 'is_enabled'],
            'wpmcp_allow_php_exec' => [Php_Snippet_Guard::class, 'is_enabled'],
            'wpmcp_enable_db_writes' => [Insert_Row::class, 'is_enabled'],
            'wpmcp_allow_js_injection' => [Custom_Js_Guard::class, 'is_enabled'],
            'wpmcp_enable_fs_writes' => [Write_File::class, 'is_enabled'],
            'wpmcp_enable_ability_bridge' => [Bridge_Guard::class, 'is_enabled'],
            'wpmcp_accept_incoming_migrations' => [Migration_Guard::class, 'accepts_incoming'],
            'wpmcp_allow_outgoing_migrations' => [Migration_Guard::class, 'allows_outgoing'],
            'wpmcp_enable_zip_install' => [Package_Guard::class, 'zip_install_enabled'],
            'wpmcp_enable_delete_plugin' => [Delete_Plugin::class, 'is_enabled'],
            'wpmcp_enable_update_plugin' => [Update_Plugin::class, 'is_enabled'],
            'wpmcp_enable_delete_theme' => [Delete_Theme::class, 'is_enabled'],
            'wpmcp_enable_update_theme' => [Update_Theme::class, 'is_enabled'],
        ];
    }

    /** The gate filter $ability declares in requires['opt_in'], if it is one of checks(). */
    public static function gate_of(?Ability $ability): ?string
    {
        $filter = null === $ability ? null : ( $ability->requires['opt_in'] ?? null );
        return is_string($filter) && isset(self::checks()[ $filter ]) ? $filter : null;
    }

    /** Whether $ability is one of the default-off dangerous, gated abilities. */
    public static function is_gated(string $ability): bool
    {
        return null !== self::filter_for($ability);
    }

    /** The opt-in filter guarding $ability, or null when it is not gated. */
    public static function filter_for(string $ability): ?string
    {
        return self::gate_of(Plugin::instance()->registrar()->find($ability));
    }

    /**
     * Whether $ability's execution gate is currently open. Ungated abilities
     * report true (there is nothing to open).
     */
    public static function is_open(string $ability): bool
    {
        return self::gate_open(self::filter_for($ability));
    }

    /** Whether the gate behind $filter (from gate_of()) is open; true for none. */
    public static function gate_open(?string $filter): bool
    {
        return null === $filter || (self::checks()[ $filter ])();
    }
}
