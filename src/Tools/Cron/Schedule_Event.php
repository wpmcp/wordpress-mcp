<?php

namespace WPMCP\Tools\Cron;

use WPMCP\Safety\Safe_Mutation;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Schedule a WP-Cron event: a recurring event (wp_schedule_event) when a
 * 'recurrence' is given, or a one-off single event (wp_schedule_single_event)
 * otherwise. A recurrence is validated against wp_get_schedules() before the
 * write, so an unknown interval is rejected rather than silently producing a
 * dead event WordPress will never run.
 *
 * Scheduling (adding/duplicating) a core-critical hook whose recurrence
 * WordPress itself manages is refused (Core_Hooks::PROTECTED): re-adding it
 * could double-run version checks or transient cleanup. So is every WPMCP
 * internal hook (Cron_Registry, issue #563), which would otherwise run a
 * backup or other background job out of band with caller-chosen arguments. Unscheduling those
 * same hooks is intentionally NOT restricted (disabling wp_version_check is a
 * legitimate hardening step) and is undoable via Unschedule_Event's snapshot.
 *
 * Hooks and args are limited the way run-event limits them (wpmcp-pro#350):
 * WP-Cron runs every event as do_action_ref_array(hook, args), so queuing
 * one is running that action later. By default only an event the site
 * already has may be queued again, with the exact args it is stored with. A hook an administrator lists in the
 * wpmcp_schedule_event_allowed_hooks filter takes any args, and the
 * run-event opt-in (wpmcp_enable_run_cron_event) opens every hook. Neither
 * reopens an internal or protected hook.
 *
 * The write routes through Safe_Mutation with object_type 'option' and
 * object_id 'cron' (the WP cron schedule lives in the 'cron' wp_option),
 * reusing the existing option snapshot/rollback path with no safety-core
 * change, so the whole cron array is restored on rollback-operation and the
 * scheduled event is undoable regardless of what else was scheduled.
 */
class Schedule_Event
{
    /** The filter an administrator lists further hooks in, which then take any args. */
    public const ALLOWED_HOOKS_FILTER = 'wpmcp_schedule_event_allowed_hooks';

    public function handle(array $args): array
    {
        $hook = isset($args['hook']) ? (string) $args['hook'] : '';
        if ('' === $hook) {
            throw new \InvalidArgumentException('A hook is required.');
        }

        if (Core_Hooks::is_internal($hook)) {
            throw new \RuntimeException(sprintf('Refusing to schedule "%s": it is one of WPMCP\'s internal hooks, queued only by the tool that owns the job.', esc_html($hook)));
        }
        if (Core_Hooks::is_protected($hook)) {
            throw new \RuntimeException(sprintf('Refusing to schedule protected core hook "%s".', esc_html($hook)));
        }

        $recurrence   = isset($args['recurrence']) ? (string) $args['recurrence'] : '';
        $event_args   = array_values((array) ($args['args'] ?? []));
        if (! self::may_queue($hook, $event_args)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the hook is escaped; the rest is a plugin literal.
            throw new \WPMCP\MCP\Opt_In_Required(
                sprintf(
                    'Scheduling "%1$s" with these args is not allowed: schedule-event queues again an event this site already has, with the args it is stored with (see list-cron-events), or a hook an administrator lists in the %2$s filter.',
                    esc_html($hook),
                    'wpmcp_schedule_event_allowed_hooks'
                ),
                'wpmcp_enable_run_cron_event',
                '',
                'WP-Cron runs the hook with these args as a site action, so the caller would choose what runs.'
            );
        }
        $default_time = time() + MINUTE_IN_SECONDS;
        $timestamp    = isset($args['timestamp']) ? (int) $args['timestamp'] : $default_time;

        if ('' !== $recurrence && ! isset(wp_get_schedules()[ $recurrence ])) {
            throw new \InvalidArgumentException(sprintf('Unknown recurrence "%s".', esc_html($recurrence)));
        }

        $out = Safe_Mutation::run(
            [
                'object_type' => 'option',
                'object_id'   => 'cron',
                'object_ref'  => $hook,
                'session_id'  => (string) ($args['session_id'] ?? 'default'),
                'tool_name'   => 'schedule-event',
                'args'        => $args,
            ],
            function () use ($hook, $recurrence, $timestamp, $event_args): void {
                if ('' !== $recurrence) {
                    $scheduled = wp_schedule_event($timestamp, $recurrence, $hook, $event_args);
                } else {
                    $scheduled = wp_schedule_single_event($timestamp, $hook, $event_args);
                }
                if (false === $scheduled) {
                    throw new \RuntimeException(sprintf('Failed to schedule event for hook "%s".', esc_html($hook)));
                }
            }
        );

        return [
            'hook'         => $hook,
            'timestamp'    => $timestamp,
            'recurrence'   => '' !== $recurrence ? $recurrence : null,
            'operation_id' => $out['operation_id'],
            'recoverable'  => true,
        ];
    }

    /**
     * Whether $hook may be queued with $event_args: the run-event opt-in is
     * open, the hook is allowlisted, or the site already has this exact
     * event (hook and args).
     *
     * @param array<int, mixed> $event_args
     */
    private static function may_queue(string $hook, array $event_args): bool
    {
        if (Run_Event::is_enabled()) {
            return true;
        }
        $allowed = apply_filters('wpmcp_schedule_event_allowed_hooks', []);
        if (is_array($allowed) && in_array($hook, $allowed, true)) {
            return true;
        }
        foreach (_get_cron_array() as $hooks) {
            foreach ($hooks[ $hook ] ?? [] as $event) {
                if (array_values($event['args']) === $event_args) {
                    return true;
                }
            }
        }
        return false;
    }
}
