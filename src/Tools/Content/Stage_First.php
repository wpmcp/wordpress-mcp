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
 * @api pro
 */
final class Stage_First
{
    /** @api pro */
    public const FILTER = 'wpmcp_require_stage_first';

    /**
     * Whether the switch is on (the opt-in screen, or the filter in code).
     *
     * @api pro
     */
    public static function is_on(): bool
    {
        return true === apply_filters('wpmcp_require_stage_first', false);
    }

    /**
     * The refusal for an Elementor write to $post_id, or null when the write
     * may go ahead.
     * @api pro
     */
    public static function refusal(int $post_id): ?\WP_Error
    {
        if (! self::is_on() || Post_Stage::original_of($post_id) > 0) {
            return null;
        }
        $status = get_post_status($post_id);
        if (! in_array($status, ['publish', 'future'], true)) {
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
}
