<?php

declare(strict_types=1);

namespace WPMCP\Tools\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Stage-first editing (wpmcp-pro#840, owner decision 2026-12-16: off by
 * default, one switch in settings). While the switch is on, an Elementor
 * write to a published page is refused with 409 and a hint to stage first;
 * a stage (duplicate-post stage:true) and an unpublished page are written as
 * before, and publish_stage stays the way a stage reaches the live page.
 * Such a page cannot be unpublished through update-post either.
 *
 * A second switch, off by default too, covers every published post and page
 * whatever built it (wordpress-mcp#1907): Safety\Live_Post_Guard asks
 * post_refusal() on each way a tool can write one.
 * @api pro
 */
final class Stage_First
{
    /** @api pro */
    public const FILTER = 'wpmcp_require_stage_first';

    /** The switch for ordinary posts and pages. */
    public const POSTS_FILTER = 'wpmcp_require_stage_first_posts';

    private const POST_TYPES = [ 'post', 'page' ];

    private const LIVE = [ 'publish', 'future' ];

    /**
     * Whether the switch is on (the opt-in screen, or the filter in code).
     *
     * @api pro
     */
    public static function is_on(): bool
    {
        return true === apply_filters('wpmcp_require_stage_first', false);
    }

    /** Whether the switch for ordinary posts and pages is on. */
    public static function covers_posts(): bool
    {
        return true === apply_filters('wpmcp_require_stage_first_posts', false);
    }

    /**
     * The refusal for any write to a published post or page, or null. A
     * stage is a draft, so it is never refused.
     *
     * @param string $instead what to do when a staged copy cannot carry the edit
     */
    public static function post_refusal(int $post_id, string $instead = ''): ?\WP_Error
    {
        if (! self::covers_posts() || ! in_array(get_post_type($post_id), self::POST_TYPES, true) || ! self::is_live($post_id)) {
            return null;
        }
        if ('' !== $instead) {
            return new \WP_Error(
                'stage_first_required',
                sprintf('Post %1$d is published and this site edits published posts and pages through a staged copy. Post %1$d was not changed. %2$s', $post_id, $instead),
                ['status' => 409, 'post_id' => $post_id]
            );
        }
        return new \WP_Error(
            'stage_first_required',
            sprintf(
                'Post %1$d is published and this site edits published posts and pages through a staged copy. Post %1$d was not changed. Call duplicate-post with post_id %1$d and stage:true, make this edit on the copy it returns, check it with diff_stage, then publish it with publish_stage. A copy carries the title, content, excerpt, terms, custom fields and page CSS. To change the address, date or status, or to delete the post, ask a person to do it in wp-admin.',
                $post_id
            ),
            ['status' => 409, 'post_id' => $post_id]
        );
    }

    /**
     * The refusal for an Elementor write to $post_id, or null when the write
     * may go ahead.
     * @api pro
     */
    public static function refusal(int $post_id): ?\WP_Error
    {
        if (! self::is_on()) {
            return self::post_refusal($post_id);
        }
        if (Post_Stage::original_of($post_id) > 0 || ! self::is_live($post_id)) {
            return null;
        }
        return new \WP_Error(
            'stage_first_required',
            sprintf(
                'Page %d is published and this site edits published pages through a stage first. Nothing was written. Call duplicate-post with post_id %d and stage:true, make this edit on the stage it returns, check it with diff_stage, then publish it with publish_stage.',
                $post_id,
                $post_id
            ),
            ['status' => 409, 'post_id' => $post_id]
        );
    }

    /**
     * The refusal for taking a published Elementor page offline by a status
     * change, or null. As a draft the page could be edited directly and then
     * published again, which is the write this switch is there to stop
     * (wordpress-mcp#1907).
     */
    public static function status_refusal(int $post_id, string $new_status): ?\WP_Error
    {
        if (in_array($new_status, self::LIVE, true) || ! self::is_elementor_page($post_id)) {
            return null;
        }
        if (null === self::refusal($post_id)) {
            return null;
        }
        return new \WP_Error(
            'stage_first_required',
            sprintf(
                'Page %d is a published Elementor page and this site edits those through a stage, so it cannot be set to "%s" here. Nothing was written. To edit it, call duplicate-post with post_id %d and stage:true, then publish_stage. To take it offline, a person changes its status in wp-admin.',
                $post_id,
                $new_status,
                $post_id
            ),
            ['status' => 409, 'post_id' => $post_id]
        );
    }

    /** Read here: the WooCommerce and Undora builds ship without the Elementor classes. */
    private static function is_elementor_page(int $post_id): bool
    {
        return (bool) get_post_meta($post_id, '_elementor_edit_mode', true);
    }

    /** Whether the post is live or scheduled, or was when it went to the trash. */
    private static function is_live(int $post_id): bool
    {
        $status = get_post_status($post_id);
        if ('trash' === $status) {
            $status = get_post_meta($post_id, '_wp_trash_meta_status', true);
        }
        return in_array($status, self::LIVE, true);
    }
}
