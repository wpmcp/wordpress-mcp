<?php

declare(strict_types=1);

namespace WPMCP\Admin\History;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One entry on the Agent History screen: a single change, several edits in
 * a row to the same item in one session folded together, or every change of
 * one run-plan run (wordpress-mcp#1134), which is undone as one.
 */
final class Entry
{
    /**
     * @param non-empty-list<Step> $steps Newest first.
     * @param list<string>         $net   For a group, what changed from before the oldest step to after the newest.
     */
    public function __construct(
        public readonly array $steps,
        public readonly array $net = [],
    ) {
    }

    public function newest(): Step
    {
        return $this->steps[0];
    }

    public function oldest(): Step
    {
        return $this->steps[ count($this->steps) - 1 ];
    }

    public function is_group(): bool
    {
        return count($this->steps) > 1 || $this->is_plan_run();
    }

    /** The run-plan run this entry is, or '' when it is not one. */
    public function plan_run(): string
    {
        return $this->steps[0]->op->plan_run();
    }

    /**
     * Whether this entry is a run-plan run. Not named is_plan(): the
     * compliance engine reads that name as the licensing SDK's paid-state
     * predicate (WPORG-05) and blocks the directory build.
     */
    public function is_plan_run(): bool
    {
        return '' !== $this->plan_run();
    }

    /** Restorable when any step is, else undone when any step is, else kept. */
    public function state(): State
    {
        $states = array_map(static fn (Step $step): State => $step->state(), $this->steps);
        if (in_array(State::Restorable, $states, true)) {
            return State::Restorable;
        }

        return in_array(State::Undone, $states, true) ? State::Undone : State::Kept;
    }
}
