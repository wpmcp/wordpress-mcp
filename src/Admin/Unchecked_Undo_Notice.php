<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Safety\Snapshot_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Tells a site that updated WPMCP which of its undo points cannot see later
 * edits (wpmcp-pro#1134): those recorded before WPMCP noted what a change
 * left behind. Undoing one puts the old version back over a newer edit, or,
 * for posts and options, asks a person to approve it first. The undo itself
 * says so too; this says it before anybody relies on one.
 *
 * Shown on the Dashboard, the Plugins screen and Agent History while such
 * undo points are left, until a site manager dismisses it. The dismissal
 * remembers the newest one it covered.
 */
final class Unchecked_Undo_Notice
{
    public const DISMISS_ACTION = 'wpmcp_dismiss_unchecked_undo';
    public const OPTION         = 'wpmcp_unchecked_undo_dismissed';

    /** Both callbacks self-gate on capability, so registration is safe. */
    public static function register(): void
    {
        add_action('admin_notices', [ self::class, 'render' ]);
        Management_Access::add_handler('admin_post_' . self::DISMISS_ACTION, [ self::class, 'handle_dismiss' ]);
    }

    /** admin_notices callback. */
    public static function render(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        self::render_for_screen($screen instanceof \WP_Screen ? $screen->id : '');
    }

    public static function render_for_screen(string $screen_id): void
    {
        // toplevel_page_wpmcp is Agent History.
        if (! in_array($screen_id, [ 'dashboard', 'plugins', 'toplevel_page_wpmcp' ], true) || ! current_user_can(Management_Access::CAPABILITY)) {
            return;
        }
        $dismissed = get_option(self::OPTION, 0);
        $found     = Snapshot_Store::unchecked_undo_points(is_numeric($dismissed) ? (int) $dismissed : 0);
        if (0 === $found['count']) {
            return;
        }
        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION . '&upto=' . $found['newest']), self::DISMISS_ACTION);
        printf(
            '<div class="notice notice-warning"><p><strong>%s</strong> %s</p><p><a class="button" href="%s">%s</a></p></div>',
            esc_html__('WPMCP: some older AI changes cannot be undone with a check for later edits.', 'wpmcp'),
            esc_html(sprintf(
                /* translators: %d: how many undo points. */
                _n(
                    '%d undo point was recorded by an earlier version, before WPMCP could tell whether the item was edited afterwards. Undoing it puts the old version back even if someone changed the item since, so look at the item first. Changes made from now on are checked where WPMCP supports it.',
                    '%d undo points were recorded by an earlier version, before WPMCP could tell whether the item was edited afterwards. Undoing one puts the old version back even if someone changed the item since, so look at the item first. Changes made from now on are checked where WPMCP supports it.',
                    $found['count'],
                    'wpmcp'
                ),
                $found['count']
            )),
            esc_url($dismiss),
            esc_html__('Dismiss', 'wpmcp')
        );
    }

    /** admin_post callback: capability and nonce, then remember what was seen. */
    public static function handle_dismiss(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to change WPMCP settings.', 'wpmcp'), '', [ 'response' => 403 ]);
        }
        check_admin_referer(self::DISMISS_ACTION);
        $upto = isset($_GET['upto']) && is_scalar($_GET['upto']) ? absint($_GET['upto']) : 0;
        update_option(self::OPTION, $upto, false);

        $back = wp_get_referer();
        wp_safe_redirect(false !== $back ? $back : admin_url());
        exit;
    }
}
