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
 *
 * The run id is also the session every undo point the run's steps create
 * records under (issue #1134): Snapshot_Store::save() and Session_Id put a
 * write made while a plan runs under the plan's own session, whatever
 * session the step named. So the id maps to the ordered list of the run's
 * operations (Snapshot_Store::list_by_session()), one rollback-session
 * undoes the whole plan, and history pruning keeps or drops the run whole.
 */
final class Plan_Context
{
    /** What every plan run id starts with, so a session can be told apart as a plan run. */
    public const PREFIX = 'plan-';

    private static string $run = '';

    /** Operation_Context's cursor when the run began. */
    private static int $mark = 0;

    /** The current plan run id, or '' outside a plan. */
    public static function run(): string
    {
        return self::$run;
    }

    /**
     * Start a plan run and return its new id: PREFIX plus 31 random hex
     * digits, 36 characters, the width of the ledger's session_id column.
     */
    public static function begin(): string
    {
        self::$run  = self::PREFIX . substr(str_replace('-', '', wp_generate_uuid4()), 0, 31);
        self::$mark = \WPMCP\Safety\Operation_Context::mark();
        return self::$run;
    }

    /**
     * The operation ids the current run's steps created so far, in order;
     * [] outside a plan.
     *
     * @return string[]
     */
    public static function operations(): array
    {
        return '' === self::$run ? [] : \WPMCP\Safety\Operation_Context::between(self::$mark);
    }

    public static function end(): void
    {
        self::$run = '';
    }

    /** Whether $session_id is a plan run's id. */
    public static function is_run(string $session_id): bool
    {
        return 1 === preg_match('/^' . self::PREFIX . '[0-9a-f]{31}$/', $session_id);
    }

    /** The session an undo point recorded under $session_id goes under: the plan run's while one runs. */
    public static function session(string $session_id): string
    {
        return '' === self::$run ? $session_id : self::$run;
    }
}
