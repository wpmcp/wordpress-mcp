<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Governance\Governance_Audit_Log;
use WPMCP\Safety\Old_Undo_Points;
use WPMCP\Safety\Old_Undo_Points_Deletion;
use WPMCP\Safety\Old_Undo_Points_Size;
use WPMCP\Safety\Old_Undo_Points_Summary;
use WPMCP\Safety\Snapshot_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * "Delete old undo points" on the Agent History screen (wpmcp-pro#1172): a
 * site manager names a number of days, sees how many undo points and how much
 * space that is, and deletes them with a second click.
 *
 * A person's action only: no ability, and nothing deletes by itself. The
 * second click carries the cut-off time and a fingerprint of the set that was
 * shown; when the set has changed since, nothing is deleted and the new
 * numbers are shown instead. A large history is deleted over several clicks,
 * each of which ends before a server time limit would.
 */
final class Delete_Undo_Points
{
    /** The admin-post action, and its nonce. */
    public const ACTION = 'wpmcp_delete_undo_points';

    public const ANCHOR = 'wpmcp-delete-undo-points';

    public const PREVIEW_NONCE = 'wpmcp_preview_undo_points';

    private const DEFAULT_DAYS = 90;
    private const MAX_DAYS     = 3650;

    public static function url(): string
    {
        return admin_url('admin.php?page=wpmcp#' . self::ANCHOR);
    }

    /** A link to the section for a notice, or '' for someone who may not use it. */
    public static function link(string $class = ''): string
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            return '';
        }

        return sprintf('<a class="%s" href="%s">%s</a>', esc_attr($class), esc_url(self::url()), esc_html__('Delete old undo points', 'wpmcp'));
    }

    /** The section on the Agent History screen. */
    public static function render(): void
    {
        $query = self::fields($_GET); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fills in the form; measuring takes the nonce below, deleting its own.
        $asked = $query['undo_days'] ?? '';
        $days  = self::days($asked);
        $shown = '' !== $asked && false !== wp_verify_nonce($query['undo_nonce'] ?? '', self::PREVIEW_NONCE);

        printf('<section class="wpmcp-history__purge" id="%1$s" tabindex="-1" aria-labelledby="%1$s-title">', esc_attr(self::ANCHOR));
        printf('<h2 id="%s-title">%s</h2>', esc_attr(self::ANCHOR), esc_html__('Delete old undo points', 'wpmcp'));
        if ($shown) {
            self::render_result($query);
        }
        echo '<p>' . esc_html__('WPMCP keeps a copy of what each AI change replaced, so the change can be undone. Deleting old copies frees space. The changes themselves stay on your site, but they can no longer be undone.', 'wpmcp') . '</p>';
        echo '<p>' . esc_html__('Changes made in one session are deleted together, counted from the newest one, so a session with a newer change is kept whole. Nothing here is deleted by itself, and AI has no tool for it.', 'wpmcp') . '</p>';
        self::render_form($shown && null === $days ? $asked : (string) ($days ?? self::DEFAULT_DAYS), $shown && null === $days);
        if ($shown && null !== $days) {
            self::render_preview($days);
        }
        echo '</section>';
    }

    private static function render_form(string $value, bool $invalid): void
    {
        $id = self::ANCHOR . '-days';
        printf('<form method="get" action="%s">', esc_url(self::url()));
        echo '<input type="hidden" name="page" value="wpmcp">';
        printf('<input type="hidden" name="undo_nonce" value="%s">', esc_attr(wp_create_nonce(self::PREVIEW_NONCE)));
        printf('<label for="%s">%s</label> ', esc_attr($id), esc_html__('Delete undo points older than this many days', 'wpmcp'));
        printf(
            '<input type="number" id="%1$s" name="undo_days" value="%2$s" min="1" max="%3$d" step="1" required class="small-text"%4$s> ',
            esc_attr($id),
            esc_attr($value),
            absint(self::MAX_DAYS),
            $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr($id) . '-error"' : ''
        );
        printf('<button type="submit" class="button">%s</button>', esc_html__('Show what would be deleted', 'wpmcp'));
        if ($invalid) {
            /* translators: %d: the largest number of days. */
            printf('<p id="%s-error" role="alert">%s</p>', esc_attr($id), esc_html(sprintf(__('Enter a whole number of days from 1 to %d.', 'wpmcp'), self::MAX_DAYS)));
        }
        echo '</form>';
    }

    private static function render_preview(int $days): void
    {
        // Undos that were cut off hold their undo points until this.
        Snapshot_Store::release_interrupted();
        $cutoff  = time() - $days * DAY_IN_SECONDS;
        $points  = self::points($cutoff);
        $summary = $points->summary();
        echo '<div class="wpmcp-history__purge-preview">';
        if (0 === $summary->points) {
            /* translators: %s: number of days. */
            echo '<p>' . esc_html(sprintf(_n('There are no undo points older than %s day to delete.', 'There are no undo points older than %s days to delete.', $days, 'wpmcp'), number_format_i18n($days))) . '</p></div>';
            return;
        }
        $count = number_format_i18n($summary->points);
        echo '<h3>' . esc_html(sprintf(
            /* translators: 1: number of undo points, 2: date and time. */
            _n('%1$s undo point from before %2$s', '%1$s undo points from before %2$s', $summary->points, 'wpmcp'),
            $count,
            Audit_Log_Page::site_time(gmdate('Y-m-d H:i:s', $cutoff))
        )) . '</h3>';
        echo '<p>' . esc_html(self::space(Old_Undo_Points_Size::measure(self::db(), $points))) . '</p>';
        echo '<p><strong>' . esc_html(_n('Once deleted, this change can no longer be undone. This cannot be reversed.', 'Once deleted, these changes can no longer be undone. This cannot be reversed.', $summary->points, 'wpmcp')) . '</strong></p>';
        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));
        foreach ([ 'action' => self::ACTION, 'undo_days' => (string) $days, 'undo_cutoff' => (string) $cutoff, 'undo_shown' => $summary->fingerprint, '_wpnonce' => wp_create_nonce(self::ACTION) ] as $name => $value) {
            printf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr($value));
        }
        printf(
            '<button type="submit" class="button wpmcp-history__purge-delete">%s</button> <a href="%s">%s</a></form></div>',
            /* translators: %s: number of undo points. */
            esc_html(sprintf(_n('Permanently delete %s undo point', 'Permanently delete %s undo points', $summary->points, 'wpmcp'), $count)),
            esc_url(admin_url('admin.php?page=wpmcp')),
            esc_html__('Cancel, keep them', 'wpmcp')
        );
    }

    private static function space(Old_Undo_Points_Size $size): string
    {
        $text = $size->complete
            /* translators: 1: total size, 2: size in the database, 3: size of backup files. */
            ? __('Space they use: about %1$s (%2$s in the database, %3$s of backup files).', 'wpmcp')
            /* translators: 1: total size, 2: size in the database, 3: size of backup files. */
            : __('Space they use: at least %1$s (%2$s in the database, %3$s of backup files). There are too many to measure them all.', 'wpmcp');

        return sprintf($text, (string) size_format($size->database + $size->files), (string) size_format($size->database), (string) size_format($size->files));
    }

    /**
     * What the last click did.
     *
     * @param array<string, string> $query
     */
    private static function render_result(array $query): void
    {
        $deleted = absint($query['undo_deleted'] ?? 0);
        $lines   = [];
        $type    = 'success';
        switch ($query['undo_result'] ?? '') {
            case 'deleted':
                /* translators: %s: number of undo points. */
                $lines[] = sprintf(_n('%s undo point was deleted.', '%s undo points were deleted.', $deleted, 'wpmcp'), number_format_i18n($deleted));
                $lines[] = __('The database may take up to a day to report the smaller size.', 'wpmcp');
                break;
            case 'more':
                $type = 'warning';
                /* translators: %s: number of undo points. */
                $lines[] = sprintf(_n('%s undo point was deleted so far.', '%s undo points were deleted so far.', $deleted, 'wpmcp'), number_format_i18n($deleted));
                $lines[] = __('The rest is shown below. Delete again to go on. Any that an undo is using right now are kept until it ends.', 'wpmcp');
                break;
            case 'changed':
                $type    = 'warning';
                $lines[] = __('Nothing was deleted: the undo history changed after you looked. Check the new numbers below.', 'wpmcp');
                break;
            case 'held':
                $type    = 'warning';
                $lines[] = __('Nothing was deleted: a background job is running and needs its undo points. Try again when it has finished.', 'wpmcp');
                break;
            case 'failed':
                $type    = 'error';
                $lines[] = __('The database refused the deletion before it was finished. What is left is shown below.', 'wpmcp');
                break;
            default:
                return;
        }
        $folders = absint($query['undo_folders'] ?? 0);
        if ($folders > 0) {
            $type = 'warning';
            /* translators: 1: number of folders, 2: folder name. */
            $lines[] = sprintf(_n('%1$s backup folder could not be deleted. Remove it by hand from %2$s in your uploads folder.', '%1$s backup folders could not be deleted. Remove them by hand from %2$s in your uploads folder.', $folders, 'wpmcp'), number_format_i18n($folders), \WPMCP\Safety\File_Backup::BACKUP_DIR);
        }
        printf('<div class="notice notice-%s inline" role="%s"><p>%s</p></div>', esc_attr($type), 'success' === $type ? 'status' : 'alert', esc_html(implode(' ', $lines)));
    }

    /** admin_post callback. */
    public static function handle(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            wp_die(esc_html(Management_Access::refusal_message()), '', [ 'response' => 403 ]);
        }
        check_admin_referer(self::ACTION);
        wp_safe_redirect(self::back(self::delete(self::fields($_POST))));
        exit;
    }

    /**
     * Delete what the form showed, or say why not.
     *
     * @param array<string, string> $post
     * @return array<string, string> The query of the screen to go back to.
     */
    public static function delete(array $post): array
    {
        $days   = self::days($post['undo_days'] ?? '');
        $cutoff = absint($post['undo_cutoff'] ?? 0);
        $back   = [ 'undo_days' => (string) ($days ?? self::DEFAULT_DAYS) ];
        // The cut-off is at least as old as the days say, whatever was sent.
        if (null === $days || 0 === $cutoff || $cutoff > time() - $days * DAY_IN_SECONDS) {
            return $back + [ 'undo_result' => 'changed' ];
        }
        if (Old_Undo_Points_Deletion::is_held()) {
            return $back + [ 'undo_result' => 'held' ];
        }
        $points  = self::points($cutoff);
        $summary = $points->summary();
        if (0 === $summary->points || ! hash_equals($summary->fingerprint, $post['undo_shown'] ?? '')) {
            return $back + [ 'undo_result' => 'changed' ];
        }

        $deletion = new Old_Undo_Points_Deletion(self::db(), $points);
        $failed   = false;
        try {
            $deletion->run();
        } catch (\RuntimeException $e) {
            $failed = true;
        }
        $done = $deletion->result();
        self::record($days, $done['deleted'], $summary, ! $failed);
        delete_transient(Snapshot_Storage_Notice::SIZE);
        $left = self::points($cutoff)->summary()->points;

        return $back + [
            'undo_result'  => $failed ? 'failed' : ($left > 0 ? 'more' : 'deleted'),
            'undo_deleted' => (string) $done['deleted'],
            'undo_folders' => (string) $done['folders_left'],
        ];
    }

    private static function record(int $days, int $deleted, Old_Undo_Points_Summary $shown, bool $ok): void
    {
        $user = wp_get_current_user();
        try {
            Governance_Audit_Log::record(
                'undo-history:delete-older-than-' . $days . '-days',
                'user:' . ($user->exists() ? $user->user_login : 'unknown'),
                $ok,
                'deleted:' . $deleted . '/' . $shown->points
            );
        } catch (\Throwable $e) {
            unset($e); // The record never blocks the action.
        }
    }

    /** @param array<string, string> $args */
    private static function back(array $args): string
    {
        $args['undo_nonce'] = wp_create_nonce(self::PREVIEW_NONCE);

        return add_query_arg(array_map('rawurlencode', $args), admin_url('admin.php?page=wpmcp')) . '#' . self::ANCHOR;
    }

    private static function days(string $value): ?int
    {
        $value = trim($value);

        return ctype_digit($value) && strlen($value) <= 4 && (int) $value >= 1 && (int) $value <= self::MAX_DAYS ? (int) $value : null;
    }

    /**
     * @param array<mixed> $input
     * @return array<string, string>
     */
    private static function fields(array $input): array
    {
        $out = [];
        foreach ([ 'undo_days', 'undo_nonce', 'undo_cutoff', 'undo_shown', 'undo_result', 'undo_deleted', 'undo_folders' ] as $name) {
            if (is_string($input[ $name ] ?? null)) {
                $out[ $name ] = sanitize_text_field(wp_unslash($input[ $name ]));
            }
        }

        return $out;
    }

    private static function points(int $cutoff): Old_Undo_Points
    {
        return new Old_Undo_Points(self::db(), $cutoff);
    }

    private static function db(): \wpdb
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }

        return $db;
    }
}
