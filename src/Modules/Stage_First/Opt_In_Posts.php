<?php

declare(strict_types=1);

namespace WPMCP\Modules\Stage_First;

use WPMCP\Api\V1\Attribute\Opt_In_Gate;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The second stage-first switch (wordpress-mcp#1907): while it is on, no
 * tool changes a published post or page directly, whatever built it. Off by
 * default, and separate from the Elementor switch (Opt_In).
 */
#[Opt_In_Gate(filter: self::FILTER, destructive: false, labels: 'opt_in_labels')]
final class Opt_In_Posts
{
    /** The same name as WPMCP\Tools\Content\Stage_First::POSTS_FILTER, which reads it. */
    public const FILTER = 'wpmcp_require_stage_first_posts';

    /** @return array<string, string> */
    public static function opt_in_labels(): array
    {
        return [self::FILTER => __('Stage-first for posts and pages: tools that change a published or scheduled post or page, its status included, need a stage copy first (duplicate-post stage:true). The AI can publish the copy itself (publish_stage). Other post types, WP-CLI, file edits and backup restores are not covered', 'wpmcp')];
    }
}
