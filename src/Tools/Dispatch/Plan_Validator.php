<?php

declare(strict_types=1);

namespace WPMCP\Tools\Dispatch;

use WPMCP\MCP\Result_Path;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The shape of a run-plan request (issue #1133, child #1689), checked in
 * full before any step runs.
 *
 *   {
 *     "steps": [
 *       {"id": "posts", "tool": "wpmcp/list-posts", "args": {"per_page": 5}},
 *       {"id": "page", "tool": "wpmcp/get-page", "args": {"id": "${posts.items[0].id}"},
 *        "when": {"path": "posts.total", "op": ">", "value": 0}},
 *       {"id": "each", "tool": "wpmcp/get-post", "foreach": "posts.items[*].id", "args": {"id": "${item}"}}
 *     ],
 *     "return": ["page.title", "each[*].title"]
 *   }
 *
 * A step has an id, a tool and optionally args, when and foreach. An arg
 * whose whole string value is "${path}" is a reference: the path uses the
 * call-tool select grammar (Result_Path) and starts with the id of an
 * EARLIER step, or with "item" (the current value) inside a foreach step.
 * when has a path, and optionally an op from OPS with a value; without an
 * op the step runs when the value at the path is truthy. foreach is a path
 * to a list from an earlier step. return lists paths that start with a
 * step id.
 *
 * Refused: unknown keys, a missing or duplicate id, more than MAX_STEPS
 * steps, a reference to a later, unknown or the same step, a malformed
 * path, a reference inside a longer string, item outside a foreach step,
 * and a when op that is not in OPS or that has no value.
 */
final class Plan_Validator
{
    public const ERROR = 'wpmcp_run_plan_invalid';

    /** The most steps one plan may have. */
    public const MAX_STEPS = 20;

    /** The comparisons a when guard may use. */
    public const OPS = ['==', '!=', '<', '>', '<=', '>='];

    /** The name that refers to the current value inside a foreach step. */
    public const ITEM = 'item';

    private const PLAN_KEYS = ['steps', 'return', 'max_bytes', 'dry_run'];
    private const STEP_KEYS = ['id', 'tool', 'args', 'when', 'foreach'];
    private const WHEN_KEYS = ['path', 'op', 'value'];

    /**
     * Null when $plan is valid, otherwise a WP_Error (code ERROR) that
     * names the step and the problem.
     *
     * @param array<mixed> $plan
     */
    public static function check(array $plan): ?\WP_Error
    {
        $unknown = array_diff(array_map('strval', array_keys($plan)), self::PLAN_KEYS);
        if ([] !== $unknown) {
            return self::error(sprintf('unknown plan key "%s"; a plan has %s', reset($unknown), implode(', ', self::PLAN_KEYS)));
        }

        $steps = $plan['steps'] ?? null;
        if (! is_array($steps) || [] === $steps || ! array_is_list($steps)) {
            return self::error('steps must be a non-empty list of {id, tool, args}');
        }
        if (count($steps) > self::MAX_STEPS) {
            return self::error(sprintf('a plan has at most %d steps; this one has %d', self::MAX_STEPS, count($steps)));
        }

        $ids = [];
        foreach ($steps as $n => $step) {
            $problem = self::check_step($step, $ids);
            if (null !== $problem) {
                $label = is_array($step) && isset($step['id']) && is_string($step['id']) && '' !== $step['id'] ? sprintf('step "%s"', $step['id']) : sprintf('step %d', $n + 1);
                return self::error($label . ': ' . $problem);
            }
            $ids[] = is_array($step) && is_string($step['id'] ?? null) ? $step['id'] : '';
        }

        if (array_key_exists('return', $plan)) {
            $return = $plan['return'];
            if (! is_array($return) || [] === $return || ! array_is_list($return)) {
                return self::error('return must be a non-empty list of paths, e.g. ["page.title"]');
            }
            foreach ($return as $path) {
                $problem = is_string($path) ? self::check_path($path, $ids, false) : 'each return path must be a string';
                if (null !== $problem) {
                    return self::error('return: ' . $problem);
                }
            }
        }

        if (array_key_exists('dry_run', $plan) && ! is_bool($plan['dry_run'])) {
            return self::error('dry_run must be true or false');
        }

        return null;
    }

    /**
     * @param list<string> $earlier ids of the steps before this one.
     */
    private static function check_step(mixed $step, array $earlier): ?string
    {
        if (! is_array($step) || array_is_list($step) && [] !== $step) {
            return 'a step is an object {id, tool, args}';
        }
        $unknown = array_diff(array_map('strval', array_keys($step)), self::STEP_KEYS);
        if ([] !== $unknown) {
            return sprintf('unknown key "%s"; a step has %s', reset($unknown), implode(', ', self::STEP_KEYS));
        }

        $id = $step['id'] ?? null;
        if (! is_string($id) || 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,39}$/', $id)) {
            return 'id is required: a letter, then up to 39 letters, digits, - or _';
        }
        if (self::ITEM === $id) {
            return sprintf('"%s" is reserved for the current foreach value', self::ITEM);
        }
        if (in_array($id, $earlier, true)) {
            return 'the id is already used by an earlier step';
        }
        if (! isset($step['tool']) || ! is_string($step['tool']) || '' === $step['tool']) {
            return 'tool is required, e.g. "wpmcp/get-page"';
        }
        if (array_key_exists('args', $step) && (! is_array($step['args']) || array_is_list($step['args']) && [] !== $step['args'])) {
            return 'args must be an object';
        }

        $loop = array_key_exists('foreach', $step);
        if ($loop) {
            $problem = is_string($step['foreach']) ? self::check_path($step['foreach'], $earlier, false) : 'foreach must be a path to a list, e.g. "posts.items[*].id"';
            if (null !== $problem) {
                return 'foreach: ' . $problem;
            }
        }

        if (array_key_exists('when', $step)) {
            $problem = self::check_when($step['when'], $earlier);
            if (null !== $problem) {
                return 'when: ' . $problem;
            }
        }

        return self::check_refs($step['args'] ?? [], $earlier, $loop);
    }

    /** @param list<string> $earlier */
    private static function check_when(mixed $when, array $earlier): ?string
    {
        if (! is_array($when) || ! isset($when['path']) || ! is_string($when['path'])) {
            return 'when is an object {path, op, value}, e.g. {"path": "posts.total", "op": ">", "value": 0}';
        }
        $unknown = array_diff(array_map('strval', array_keys($when)), self::WHEN_KEYS);
        if ([] !== $unknown) {
            return sprintf('unknown key "%s"; when has %s', reset($unknown), implode(', ', self::WHEN_KEYS));
        }
        $has_op = array_key_exists('op', $when);
        if ($has_op && ! in_array($when['op'], self::OPS, true)) {
            return sprintf('op must be one of %s', implode(' ', self::OPS));
        }
        if ($has_op !== array_key_exists('value', $when)) {
            return 'op and value go together; leave both out to test that the value is truthy';
        }
        if ($has_op && ! (is_scalar($when['value']) || null === $when['value'])) {
            return 'value must be a string, number, boolean or null';
        }

        return self::check_path($when['path'], $earlier, false);
    }

    /**
     * Every reference inside $value, checked.
     *
     * @param list<string> $earlier
     */
    private static function check_refs(mixed $value, array $earlier, bool $loop): ?string
    {
        if (is_array($value)) {
            foreach ($value as $inner) {
                $problem = self::check_refs($inner, $earlier, $loop);
                if (null !== $problem) {
                    return $problem;
                }
            }
            return null;
        }
        if (! is_string($value) || ! str_contains($value, '${')) {
            return null;
        }

        $path = self::reference($value);
        if (null === $path) {
            return sprintf('"%s": a reference must be the whole value, e.g. "${posts.items[0].id}"', $value);
        }

        return self::check_path($path, $earlier, $loop);
    }

    /**
     * The path inside a "${path}" value, or null when the value is not
     * exactly one reference.
     */
    public static function reference(string $value): ?string
    {
        if (1 !== preg_match('/^\$\{([^{}$]*(?:\{[^{}$]*\})?)\}$/', $value, $m)) {
            return null;
        }

        return trim($m[1]);
    }

    /**
     * A path must parse and start with an earlier step id (or item, inside
     * a foreach step).
     *
     * @param list<string> $earlier
     */
    private static function check_path(string $path, array $earlier, bool $item_allowed): ?string
    {
        $steps = Result_Path::parse($path);
        if ($steps instanceof \WP_Error) {
            return $steps->get_error_message();
        }
        $first = 'key' === $steps[0]['kind'] ? $steps[0]['key'] : '';
        if (self::ITEM === $first) {
            return $item_allowed ? null : sprintf('"%s" names the current value and is only valid in the args of a foreach step', $path);
        }
        if (! in_array($first, $earlier, true)) {
            return sprintf('"%s" must start with the id of an earlier step (%s)', $path, [] === $earlier ? 'there is none' : implode(', ', $earlier));
        }

        return null;
    }

    private static function error(string $message): \WP_Error
    {
        return new \WP_Error(self::ERROR, 'Invalid plan, nothing ran: ' . $message . '.', ['status' => 400]);
    }
}
