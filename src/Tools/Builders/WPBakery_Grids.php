<?php

declare(strict_types=1);

namespace WPMCP\Tools\Builders;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WPBakery's copy of the grids on a page (wpmcp-pro#1149).
 *
 * A visitor's browser asks for a grid's items by AJAX, and WPBakery answers
 * from a copy of the grid's shortcode in the page's meta, not from the page.
 * It refreshes that copy only when its own editor saves, so any other write
 * leaves visitors with the old grid, or with none.
 */
final class WPBakery_Grids
{
    private const META_KEY = '_vc_post_settings';

    /**
     * Refresh the copy after a content write. WPBakery builds it, on the
     * filter its own save uses, and the page's other settings stay. Without
     * WPBakery loaded nothing can build it, and it is left as it is. The
     * post snapshot holds this meta, so undo covers it.
     */
    public static function refresh(int $post_id): void
    {
        if (! has_filter('vc_hooks_vc_post_settings')) {
            return;
        }
        $stored = get_post_meta($post_id, self::META_KEY, true);
        $before = is_array($stored) ? $stored : [];
        $post   = get_post($post_id);
        if (! $post instanceof \WP_Post || (! isset($before['vc_grid_id']) && ! str_contains($post->post_content, 'vc_gid:'))) {
            return;
        }
        $kept = $before;
        unset($kept['vc_grid_id']);
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPBakery's own filter.
        $after = apply_filters('vc_hooks_vc_post_settings', $kept, $post_id, $post);
        if (! is_array($after) || $after === $before) {
            return;
        }
        if ([] === $after) {
            delete_post_meta($post_id, self::META_KEY);
            return;
        }
        update_post_meta($post_id, self::META_KEY, wp_slash($after));
    }
}
