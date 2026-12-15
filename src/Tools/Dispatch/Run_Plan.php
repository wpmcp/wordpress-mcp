<?php

declare(strict_types=1);

namespace WPMCP\Tools\Dispatch;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Plan_Context;
use WPMCP\MCP\Registrar;
use WPMCP\MCP\Result_Limits;
use WPMCP\MCP\Result_Path;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\Plugin;
use WPMCP\Safety\Person_Confirmation;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * wpmcp/run-plan (issue #1133): several tool calls in one request, the
 * later ones reading values from the earlier ones. The plan's shape is
 * Plan_Validator's; this class runs it.
 *
 * SECURITY MODEL - a plan can do nothing a direct call could not:
 *
 *  - Every call a step makes goes through Call_Tool::handle(), so through
 *    the target's registered WP_Ability::execute(): input validation, the
 *    target's own permission callback (capability, live Governance,
 *    identity scope, the tier re-check, audited under the TARGET's
 *    name), the rate limiter and the tool's own safety path. A foreach step
 *    makes one such call per item. Nothing here touches a raw handler.
 *  - Only wpmcp's own registered tools can be steps (Call_Tool's
 *    allowlist). The meta-tools and run-plan itself are refused, so a plan
 *    cannot nest or wrap the dispatcher. run-plan is not one of the
 *    compact-mode meta-tools (the compact surface stays the same five
 *    tools); in compact mode it is reached through call-tool, and its
 *    steps still each run their own checks.
 *  - Write steps (#1700) run only where Pro tools run (Registrar's tier
 *    rule); elsewhere a plan with one is refused before ANY step runs, or
 *    with dry_run the write is listed with its resolved args and never
 *    called (#1696). A write step goes through the same call-tool path as a
 *    direct call: permission, approval, rate limit and the tool's own
 *    snapshot. Every undo point the run creates records under the plan run's
 *    own session (#1134), so rollback-session with the plan_run id undoes
 *    the whole plan as one action. A write step may not name a session_id
 *    (the plan owns it) and the undo tools cannot be steps.
 *  - A person's confirmation is never inherited from the run-plan call:
 *    every step runs outside the transport's confirmation and without
 *    elicitation, so a step that needs a person is refused with the
 *    wp-admin approval request a client that cannot ask gets, and the
 *    plan's error is not one a transport answers by re-running the plan.
 *  - Every request log and audit row a step writes carries the plan run
 *    id (Plan_Context, #1698), which the result reports.
 *  - The first failing step stops the plan with that step's own error
 *    code, the same one call-tool returns, plus which step failed and
 *    which steps completed. Later steps do not run.
 *  - Limits: Plan_Validator::MAX_STEPS steps, MAX_FOREACH items per loop
 *    (checked before the loop runs), and every call spends the caller's
 *    shared rate-limit budget, so a plan never gets more calls than the
 *    same requests made one by one.
 *
 * References ("${step.path}"), when guards, foreach and return all use the
 * call-tool select grammar (Result_Path). A path that does not resolve
 * fails the plan naming the step, never an empty value.
 *
 * @phpstan-type Step array{id: string, tool: string, args?: array<mixed>, when?: array<string,mixed>, foreach?: string}
 */
final class Run_Plan
{
    public const NAME  = 'wpmcp/run-plan';
    public const ERROR = 'wpmcp_run_plan_failed';

    /** The undo tools, which cannot be plan steps: a plan is undone as a whole. */
    private const UNDO_PREFIX = 'wpmcp/rollback-';

    /** The most items one foreach step may loop over. */
    public const MAX_FOREACH = 50;

    /**
     * The wpmcp/run-plan ability. Annotated like call-tool (not read-only,
     * may be destructive), since a plan can carry write steps. Not a
     * compact-mode meta-tool: compact clients reach it through call-tool,
     * and the compact surface stays the same.
     */
    public static function ability(): Ability
    {
        return new Ability(
            'wpmcp/run-plan',
            'free',
            'Up to 20 tool calls in one request, each under its own checks; rollback-session plan_run undoes its writes. steps: [{id,tool,args,when,foreach}]; an arg "${id.path}" is an earlier result (select paths). return: paths. dry_run: list writes',
            [
                'type'       => 'object',
                'properties' => [
                    'steps'     => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                    'return'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'max_bytes' => [ 'type' => 'integer' ],
                    'dry_run'   => [ 'type' => 'boolean' ],
                ],
                'required'   => [ 'steps' ],
            ],
            [new self(), 'handle'],
            'edit_posts',
            'dispatch',
            'update',
            false,
            true,
            false
        );
    }

    /**
     * @param array<mixed> $args
     * @return array<string,mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        $invalid = Plan_Validator::check($args);
        if (null !== $invalid) {
            return $invalid;
        }
        $limits = Result_Limits::parse(array_intersect_key($args, ['max_bytes' => true]));
        if ($limits instanceof \WP_Error) {
            return $limits;
        }

        /** @var list<Step> $steps checked by Plan_Validator above */
        $steps   = $args['steps'];
        $dry     = true === ($args['dry_run'] ?? false);
        $refused = self::refuse_unrunnable($steps, $dry);
        if (null !== $refused) {
            return $refused;
        }

        // Every log and audit row written while the steps run carries this
        // id (#1698); the result reports it.
        $run = Plan_Context::begin();
        try {
            $out = self::run_steps($steps, $dry);
            // The undo points the steps created, in order (#1134): all
            // under the run's own session, so rollback-session with the
            // plan_run id undoes the whole plan.
            $operations = Plan_Context::operations();
        } finally {
            Plan_Context::end();
        }
        if ($out instanceof \WP_Error) {
            return $out;
        }

        $value = $out['results'];
        if (isset($args['return']) && is_array($args['return'])) {
            $value = self::project($out['results'], $out['not_run'], $args['return']);
            if ($value instanceof \WP_Error) {
                return $value;
            }
        }

        return [
            'plan_run' => $run,
            'steps'    => $out['report'],
            'result'   => Result_Limits::apply($value, 0, $limits[1]),
        ] + ([] === $operations ? [] : ['operations' => $operations, 'undo' => ['tool' => 'wpmcp/rollback-session', 'session_id' => $run]])
            + ($dry ? ['dry_run' => true, 'writes' => $out['writes']] : []);
    }

    /**
     * The steps, in order. In a dry run a write step is not called: it is
     * listed with its resolved args instead (#1696), and a later step that
     * reads its result fails.
     *
     * @param list<Step> $steps
     * @return array{results: array<string,mixed>, not_run: array<string,string>, report: list<array<string,mixed>>, writes: list<array<string,mixed>>}|\WP_Error
     */
    private static function run_steps(array $steps, bool $dry): array|\WP_Error
    {
        $registrar = Plugin::instance()->registrar();
        $results   = [];
        $not_run   = [];
        $report    = [];
        $writes    = [];
        $call      = new Call_Tool();
        foreach ($steps as $step) {
            $id   = $step['id'];
            $tool = $step['tool'];

            if (isset($step['when'])) {
                $go = self::guard($step['when'], $results, $not_run);
                if ($go instanceof \WP_Error) {
                    return self::fail($id, $tool, $go, $report);
                }
                if (! $go) {
                    $report[]       = ['id' => $id, 'tool' => $tool, 'status' => 'skipped'];
                    $not_run[ $id ] = 'was skipped by its when guard';
                    continue;
                }
            }

            $ability  = $registrar->get($tool);
            $write    = $dry && null !== $ability && ! self::is_read($ability);
            $template = $step['args'] ?? [];
            $items    = [null];
            if (isset($step['foreach'])) {
                $items = self::lookup($results, $step['foreach'], $not_run);
                if ($items instanceof \WP_Error) {
                    return self::fail($id, $tool, $items, $report);
                }
                if (! is_array($items) || ! array_is_list($items)) {
                    return self::fail($id, $tool, self::error(sprintf('foreach "%s" is not a list', $step['foreach'])), $report);
                }
                if (count($items) > self::MAX_FOREACH) {
                    return self::fail($id, $tool, self::error(sprintf('foreach "%s" has %d items; the most is %d, so the loop did not start', $step['foreach'], count($items), self::MAX_FOREACH)), $report);
                }
            }

            $out = [];
            foreach ($items as $item) {
                $arguments = self::resolve($template, $results, $not_run, $item, isset($step['foreach']));
                if ($arguments instanceof \WP_Error) {
                    return self::fail($id, $tool, $arguments, $report);
                }
                if ($write) {
                    $writes[] = ['id' => $id, 'tool' => $tool, 'args' => $arguments];
                    continue;
                }
                // A person's confirmation of the run-plan call is not one
                // of its steps, and a transport must not ask and re-run
                // the whole plan: every step runs without either.
                $result = Person_Confirmation::within(false, false, static fn () => $call->handle(['name' => $tool, 'arguments' => (array) $arguments]));
                if ($result instanceof \WP_Error) {
                    return self::fail($id, $tool, $result, $report);
                }
                $out[] = $result;
            }

            $entry = ['id' => $id, 'tool' => $tool, 'status' => $write ? 'dry_run' : 'ok'];
            if (isset($step['foreach'])) {
                $entry['calls'] = count($items);
            }
            $report[] = $entry;
            if ($write) {
                $not_run[ $id ] = 'is a write step, which a dry run does not call';
                continue;
            }
            $results[ $id ] = isset($step['foreach']) ? $out : $out[0];
        }

        return ['results' => $results, 'not_run' => $not_run, 'report' => $report, 'writes' => $writes];
    }

    /**
     * Refuse the whole plan, before anything runs, when a step names a
     * meta-tool or a tool that changes the site. A tool this site does not
     * have is left to its step, which fails with call-tool's own error.
     *
     * @param list<Step> $steps
     */
    private static function refuse_unrunnable(array $steps, bool $dry): ?\WP_Error
    {
        $registrar = Plugin::instance()->registrar();
        foreach ($steps as $step) {
            $tool = $step['tool'];
            if (self::NAME === $tool || in_array($tool, Tool_Exposure::META_ABILITIES, true)) {
                return new \WP_Error(
                    'wpmcp_run_plan_meta',
                    sprintf('Step "%s": %s is a meta-tool and cannot be a plan step. Nothing ran.', $step['id'], $tool),
                    ['status' => 400, 'plan_step' => $step['id']]
                );
            }
            $ability = $registrar->get($tool);
            if (null === $ability || self::is_read($ability)) {
                continue;
            }
            if (str_starts_with($tool, self::UNDO_PREFIX)) {
                return new \WP_Error(
                    'wpmcp_run_plan_undo',
                    sprintf('Step "%s": %s is an undo tool and cannot be a plan step; a plan is undone as a whole with rollback-session and its plan_run id. Nothing ran.', $step['id'], $tool),
                    ['status' => 400, 'plan_step' => $step['id']]
                );
            }
            if (isset($step['args']) && array_key_exists('session_id', $step['args'])) {
                return new \WP_Error(
                    'wpmcp_run_plan_session',
                    sprintf('Step "%s": a write step cannot name a session_id: every write in a plan records under the plan run, so one undo reverts the plan. Drop session_id. Nothing ran.', $step['id']),
                    ['status' => 400, 'plan_step' => $step['id']]
                );
            }
            if (! $dry && ! Registrar::tier_permitted('pro')) {
                return new \WP_Error(
                    'wpmcp_run_plan_write',
                    sprintf('Step "%s": %s changes the site, and write steps in a plan are not part of the WPMCP edition on this site (the account owner can switch it to one that includes them). Call it directly or through call-tool, or list it with dry_run. Nothing ran.', $step['id'], $tool),
                    ['status' => 400, 'plan_step' => $step['id']]
                );
            }
        }

        return null;
    }

    private static function is_read(Ability $ability): bool
    {
        return 'read' === $ability->operation && $ability->read_only_hint;
    }

    /**
     * $value with every "${path}" string replaced by the value at the path.
     *
     * @param array<string,mixed> $results
     * @param array<string,string> $not_run why each step without a result has none
     */
    private static function resolve(mixed $value, array $results, array $not_run, mixed $item, bool $loop): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $inner) {
                $resolved = self::resolve($inner, $results, $not_run, $item, $loop);
                if ($resolved instanceof \WP_Error) {
                    return $resolved;
                }
                $out[ $key ] = $resolved;
            }
            return $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        $path = Plan_Validator::reference($value);
        if (null === $path) {
            return $value;
        }

        return $loop ? self::lookup($results + [Plan_Validator::ITEM => $item], $path, $not_run) : self::lookup($results, $path, $not_run);
    }

    /**
     * The value at $path in the results so far; a step skipped by its when
     * guard has no result, and a path into it says so.
     *
     * @param array<string,mixed> $results
     * @param array<string,string> $not_run why each step without a result has none
     */
    private static function lookup(array $results, string $path, array $not_run): mixed
    {
        $steps = Result_Path::parse($path);
        if ($steps instanceof \WP_Error) {
            return $steps;
        }
        $first = $steps[0]['key'];
        if (! array_key_exists($first, $results)) {
            return self::error(sprintf('"%s" reads step "%s", which %s', $path, $first, $not_run[ $first ] ?? 'did not run'));
        }

        return Result_Path::get($results, $path);
    }

    /**
     * Whether a when guard lets its step run.
     *
     * @param array<string,mixed> $when
     * @param array<string,mixed> $results
     * @param array<string,string> $not_run why each step without a result has none
     */
    private static function guard(array $when, array $results, array $not_run): bool|\WP_Error
    {
        $value = self::lookup($results, self::text($when['path'] ?? ''), $not_run);
        if ($value instanceof \WP_Error) {
            return $value;
        }
        if (! isset($when['op'])) {
            return ! (null === $value || false === $value || 0 === $value || 0.0 === $value || '' === $value || [] === $value);
        }

        $op    = self::text($when['op']);
        $other = $when['value'] ?? null;
        if (is_numeric($value) && is_numeric($other)) {
            $cmp = (float) $value <=> (float) $other;
        } elseif (is_string($value) && is_string($other)) {
            $cmp = strcmp($value, $other) <=> 0;
        } elseif ('==' === $op || '!=' === $op) {
            return ('==' === $op) === ($value === $other);
        } else {
            return self::error(sprintf('when "%s" %s %s: only numbers or only strings can be ordered', self::text($when['path'] ?? ''), $op, (string) wp_json_encode($other)));
        }

        return match ($op) {
            '=='    => 0 === $cmp,
            '!='    => 0 !== $cmp,
            '<'     => $cmp < 0,
            '>'     => $cmp > 0,
            '<='    => $cmp <= 0,
            default => $cmp >= 0,
        };
    }

    /**
     * The return paths, keyed by path.
     *
     * @param array<string,mixed> $results
     * @param array<string,string> $not_run why each step without a result has none
     * @param array<mixed>        $paths
     * @return array<string,mixed>|\WP_Error
     */
    private static function project(array $results, array $not_run, array $paths): array|\WP_Error
    {
        $out = [];
        foreach ($paths as $path) {
            $path  = self::text($path);
            $value = self::lookup($results, $path, $not_run);
            if ($value instanceof \WP_Error) {
                return new \WP_Error(self::ERROR, 'Every step ran, but a return path failed: ' . $value->get_error_message(), ['status' => 400, 'return_path' => $path]);
            }
            $out[ $path ] = $value;
        }

        return $out;
    }

    /**
     * The failing step's own error, with the step named in the message and
     * which step failed and which completed in the data. The code is kept,
     * so it is the same one a direct call or call-tool gives.
     *
     * @param list<array<string,mixed>> $report
     */
    private static function fail(string $id, string $tool, \WP_Error $error, array $report): \WP_Error
    {
        $code = $error->get_error_code();
        $data = $error->get_error_data($code);
        $data = is_array($data) ? $data : (null === $data ? [] : ['detail' => $data]);

        $done = Plan_Context::operations();
        $undo = [] === $done ? '' : sprintf(' The steps before it made %d change(s); rollback-session with session_id %s undoes them.', count($done), Plan_Context::run());

        return new \WP_Error(
            $code,
            sprintf('Plan step "%s" (%s) failed, so the steps after it did not run: %s', $id, $tool, $error->get_error_message($code)) . $undo,
            $data + [
                'plan_step'  => $id,
                'plan_tool'  => $tool,
                'plan_steps' => $report,
                'plan_run'   => Plan_Context::run(),
            ] + ([] === $done ? [] : ['plan_operations' => $done])
        );
    }

    /** A scalar as a string; anything else as ''. */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function error(string $message): \WP_Error
    {
        return new \WP_Error(self::ERROR, $message . '.', ['status' => 400]);
    }
}
