<?php

namespace WPMCP\Tools\Backup;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Who may run the whole-database tools (issue #525).
 *
 * On multisite, Db_Dumper and the restore prefix check work on the BASE
 * prefix: a backup holds every site's tables plus the global ones
 * (users with their password hashes, usermeta, sitemeta, blogs), and a
 * restore can write any of them. That is network administration, so on
 * multisite these tools take manage_network_options (super admins), not
 * the manage_options every sub-site administrator holds on its own blog.
 * A sub-site admin restoring sitemeta with its own login in site_admins
 * was a full network takeover.
 *
 * Gating rather than scoping a sub-site caller to its own $wpdb->prefix
 * tables: the archive format, the restore prefix check and the import
 * policy all assume one whole install, and a per-site variant would need
 * its own format, table filter and restore rules to be safe. Refusing is
 * the fail-closed fix; a per-site backup can come later as its own
 * feature. Single site is unchanged: capability() is manage_options there
 * and assert_caller() never refuses.
 *
 * The ability layer enforces capability(). assert_caller() repeats the
 * check inside the engine (Db_Dumper, Restore_Site_Backup, Safety_Archive
 * and the migration handlers), so a path that reaches them without going
 * through an ability's permission check is refused too. A request with no
 * signed-in user (the WP-Cron run of a backup job already queued through
 * the gated trigger-backup) is let through: there is no caller to scope.
 * That rests on the job runner, not on the queue being unreachable: agents
 * cannot queue WPMCP's own cron hooks (Core_Hooks::is_internal(), issue
 * #563), Run_Backup_Job runs only a job that is still queued, and it
 * re-checks the capability of the user who queued it (or, for a scheduled
 * job, the schedule's creator).
 */
class Network_Scope
{
    public const NETWORK_CAPABILITY = 'manage_network_options';

    /** The capability the whole-database tools are registered with. */
    public static function capability(): string
    {
        return is_multisite() ? self::NETWORK_CAPABILITY : 'manage_options';
    }

    /** Whether the current request may work on the whole database. */
    public static function allows_current_user(): bool
    {
        if (! is_multisite() || 0 === get_current_user_id()) {
            return true;
        }

        return current_user_can(self::NETWORK_CAPABILITY);
    }

    /**
     * @param string $what What was refused, for the message.
     * @throws \RuntimeException When a signed-in user on multisite lacks the network capability.
     */
    public static function assert_caller(string $what): void
    {
        if (self::allows_current_user()) {
            return;
        }

        throw new \RuntimeException(sprintf(
            '%s refused: on a multisite network this works on every site\'s tables and the network user table, so it needs a network administrator (manage_network_options).',
            esc_html($what)
        ));
    }

    /**
     * The refusal for a whole-database write by a signed-in user without
     * unfiltered_html, or null (wpmcp-pro#454). A restore, an incoming site
     * archive or a URL rewrite stores every post, option and builder row as
     * raw SQL, which kses cannot judge, so it needs the user WordPress trusts
     * with unfiltered markup: on a single site with DISALLOW_UNFILTERED_HTML
     * an administrator holds manage_options but not unfiltered_html. A
     * request with no signed-in user is let through as in
     * allows_current_user(); the restore job runs as the user who queued it.
     */
    public static function unfiltered_html_refusal(string $what): ?\WP_Error
    {
        if (0 === get_current_user_id() || current_user_can('unfiltered_html')) {
            return null;
        }

        return new \WP_Error(
            \WPMCP\Safety\Kses_Safety::CODE,
            sprintf(
                '%s refused: it writes the whole database as raw rows, which cannot be checked for markup or code, so it needs the unfiltered_html capability. Nothing was changed.',
                $what
            ),
            ['status' => 403]
        );
    }

    /**
     * Throw unfiltered_html_refusal() when it applies.
     *
     * @throws \WPMCP\Safety\Post_Write_Refused
     */
    public static function assert_unfiltered_html(string $what): void
    {
        $refusal = self::unfiltered_html_refusal($what);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new \WPMCP\Safety\Post_Write_Refused($refusal);
        }
    }
}
