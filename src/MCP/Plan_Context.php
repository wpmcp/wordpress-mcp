<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The id of the run-plan run in progress (issue #1133, child #1698), so the
 * request log and the governance audit log can tag each step's row with
 * the plan it belongs to. Empty outside a plan. run-plan never nests (a
 * plan cannot call run-plan), so one value is enough.
 */
final class Plan_Context
{
    private static string $run = '';

    /** The current plan run id, or '' outside a plan. */
    public static function run(): string
    {
        return self::$run;
    }

    /** Start a plan run and return its new id. */
    public static function begin(): string
    {
        self::$run = wp_generate_uuid4();
        return self::$run;
    }

    public static function end(): void
    {
        self::$run = '';
    }
}
