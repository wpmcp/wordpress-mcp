<?php

declare(strict_types=1);

namespace WPMCP\Modules\Stage_First;

use WPMCP\Api\V1\Attribute\Opt_In_Gate;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The settings switch for stage-first editing (wpmcp-pro#840): while it is
 * on, an Elementor write to a published page is refused until it targets a
 * stage made with duplicate-post stage:true. Off by default.
 */
#[Opt_In_Gate(filter: self::FILTER, destructive: false, labels: 'opt_in_labels')]
final class Opt_In
{
    /** The same name as WPMCP\Tools\Content\Stage_First::FILTER, which reads it. */
    public const FILTER = 'wpmcp_require_stage_first';

    /** @return array<string, string> */
    public static function opt_in_labels(): array
    {
        return [self::FILTER => __('Stage-first editing: Elementor edits to a published page need a stage copy first (duplicate-post stage:true), published with publish_stage', 'wpmcp')];
    }
}
