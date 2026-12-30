<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Safety\Snapshot_Store;
use WPMCP\Transients;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Tells a site when its undo history takes a lot of database space
 * (wpmcp-pro#576), in Site Health and in a notice on the Dashboard, the
 * Plugins screen and Agent History. The history is unlimited with Pro, so it
 * can grow for years. Nothing is deleted: how much to keep is the owner's
 * decision, and the text says how to set it.
 *
 * A dismissed notice returns once the history is half as large again.
 */
final class Snapshot_Storage_Notice
{
    public const DISMISS_ACTION = 'wpmcp_dismiss_snapshot_storage';
    public const OPTION         = 'wpmcp_snapshot_storage_dismissed';

    /** Transient: the size the notice goes by, so a page view does not measure the table. */
    public const SIZE = 'wpmcp_snapshot_storage_bytes';

    private const DEFAULT_LIMIT = 500 * MB_IN_BYTES;

    /** The callbacks self-gate on capability, so registration is safe. */
    public static function register(): void
    {
        add_filter('site_status_tests', [ self::class, 'add_test' ]);
        add_action('admin_notices', [ self::class, 'render' ]);
        Management_Access::add_handler('admin_post_' . self::DISMISS_ACTION, [ self::class, 'handle_dismiss' ]);
    }

    /** site_status_tests callback. */
    public static function add_test(mixed $tests): mixed
    {
        if (is_array($tests) && is_array($tests['direct'] ?? null)) {
            $tests['direct']['wpmcp_undo_history_size'] = [
                'label' => __('WPMCP undo history size', 'wpmcp'),
                'test'  => [ self::class, 'site_health' ],
            ];
        }
        return $tests;
    }

    /** @return array<string, mixed> The Site Health result. */
    public static function site_health(): array
    {
        $size = Snapshot_Store::storage_bytes();
        $over = self::is_over($size);

        return [
            'label'       => $over
                ? __('WPMCP undo history takes a lot of database space', 'wpmcp')
                : __('WPMCP undo history is a reasonable size', 'wpmcp'),
            'status'      => $over ? 'recommended' : 'good',
            'badge'       => [ 'label' => __('Performance', 'wpmcp'), 'color' => 'blue' ],
            'description' => '<p>' . esc_html($over ? self::text($size) : __('WPMCP keeps a copy of what each AI change replaced, so the change can be undone.', 'wpmcp')) . '</p>',
            'actions'     => '',
            'test'        => 'wpmcp_undo_history_size',
        ];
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
        $size = get_transient(self::SIZE);
        if (! is_numeric($size)) {
            $size = Snapshot_Store::storage_bytes();
            Transients::set(self::SIZE, $size, 12 * HOUR_IN_SECONDS);
        }
        $size      = (int) $size;
        $dismissed = get_option(self::OPTION, 0);
        if (! self::is_over($size) || $size < 1.5 * (is_numeric($dismissed) ? (int) $dismissed : 0)) {
            return;
        }
        printf(
            '<div class="notice notice-warning"><p><strong>%s</strong> %s</p><p><a class="button" href="%s">%s</a></p></div>',
            esc_html__('WPMCP: your undo history takes a lot of database space.', 'wpmcp'),
            esc_html(self::text($size)),
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION), self::DISMISS_ACTION)),
            esc_html__('Dismiss', 'wpmcp')
        );
    }

    /** admin_post callback: capability and nonce, then remember the size that was seen. */
    public static function handle_dismiss(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to change WPMCP settings.', 'wpmcp'), '', [ 'response' => 403 ]);
        }
        check_admin_referer(self::DISMISS_ACTION);
        update_option(self::OPTION, Snapshot_Store::storage_bytes(), false);

        $back = wp_get_referer();
        wp_safe_redirect(false !== $back ? $back : admin_url());
        exit;
    }

    private static function is_over(int $size): bool
    {
        /**
         * The size in bytes above which the undo history is reported. 0 turns
         * the warning off. It never deletes anything.
         *
         * @param int $bytes 500 MB.
         */
        $limit = apply_filters('wpmcp_snapshot_storage_limit', self::DEFAULT_LIMIT);

        return $limit > 0 && $size > $limit;
    }

    private static function text(int $size): string
    {
        return sprintf(
            /* translators: 1: size, such as 612 MB. 2: number of undo points. 3: the name of a WordPress filter. */
            __('It uses %1$s for %2$s undo points. Nothing is deleted for you. To keep fewer, set the number of undo points with the %3$s filter: the oldest ones are then removed at the next AI change, and can no longer be undone.', 'wpmcp'),
            (string) size_format($size),
            number_format_i18n(Snapshot_Store::row_count()),
            'wpmcp_snapshot_history_limit'
        );
    }
}
