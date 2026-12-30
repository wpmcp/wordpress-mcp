<?php

namespace WPMCP\Tools;

use WPMCP\MCP\Plan_Context;
use WPMCP\Safety\Rollback_Conflict;
use WPMCP\Safety\Rollback_Conflicts;
use WPMCP\Safety\Rollback_Service;
use WPMCP\Safety\Session_Id;
use WPMCP\Safety\Undo_Recovery;

if (! defined('ABSPATH')) {
    exit;
}

class Rollback_Session
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        $session_id = is_scalar($args['session_id'] ?? null) ? (string) $args['session_id'] : '';
        // "current": the session this connection's writes record under when
        // they name none (wpmcp-pro#598).
        if (Session_Id::CURRENT === $session_id) {
            $session_id = Session_Id::current();
        }
        // A preview restores nothing (wpmcp-pro#225).
        if (true === ($args['preview'] ?? false)) {
            return Rollback_Service::preview_session($session_id, Rollback_Conflicts::mode($args['mode'] ?? null), is_string($args['approval_id'] ?? null) ? $args['approval_id'] : '');
        }
        $mode     = Rollback_Conflicts::mode($args['mode'] ?? null);
        $approval = is_string($args['approval_id'] ?? null) ? $args['approval_id'] : '';
        $plan     = null;
        try {
            // A run-plan run (issue #1134) is undone as one action, with
            // what happened to each of its operations.
            if (Plan_Context::is_run($session_id)) {
                $plan  = Undo_Recovery::wanted(static fn (): array => Rollback_Service::restore_plan_run($session_id, $mode, $approval));
                $count = $plan['restored_count'];
            } else {
                $count = Undo_Recovery::wanted(static fn (): int => Rollback_Service::restore_session($session_id, $mode, $approval));
            }
        } catch (Rollback_Conflict $e) {
            // An object changed since: refused before anything changed.
            Rollback_Service::take_warnings();
            return $e->error();
        }

        // Non-fatal conflict findings (currently only from db_rows restores:
        // rows that changed, vanished, or were reclaimed since an operation).
        $out = [
            'restored_count' => $count,
            'warnings'       => Rollback_Service::take_warnings(),
        ];
        // What actually happened, row by row: undo points recorded as undone
        // (rows_restored) and live ones left (rows_skipped: refused,
        // skipped or not applied). restored_count keeps its old meaning. A
        // forced restore of undo points without a fingerprint reports what
        // read back verified separately (restorations_verified,
        // wpmcp-pro#293).
        $out = array_merge($out, Rollback_Service::take_session_counts());
        if (null !== $plan) {
            $out['plan_run']   = $plan['plan_run'];
            $out['operations'] = $plan['operations'];
        }
        // mode non_conflicting skipped the objects that changed since: a
        // partial restore, never reported as a full one (wpmcp-pro#225).
        $skipped = Rollback_Service::take_skipped();
        if ([] !== $skipped) {
            $out['partial']           = true;
            $out                      = Rollback_Service::skipped_result($out, $skipped);
        }
        // A created post the undo moved to the trash is named (issue #822):
        // restore-post brings it back.
        $trashed = Rollback_Service::take_trashed();
        if ([] !== $trashed) {
            $out['moved_to_trash'] = $trashed;
        }
        // Types with no "changed since" check: later WPMCP operations were
        // looked for, changes made outside it were not (wordpress-mcp#1913).
        $not_checked = Rollback_Service::take_not_checked();
        if ([] !== $not_checked) {
            $out['outside_changes_not_checked'] = $not_checked;
        }
        // An ordinary undo can be undone as well (wpmcp-pro#574).
        $out      = Undo_Recovery::result($out, $count > 0);
        $recovery = Rollback_Service::take_recovery();
        if (null !== $recovery) {
            $out['forced']           = true;
            $out['recovery_session'] = $recovery['session_id'];
            $out                     = Rollback_Service::legacy_result($out, $recovery);
        }
        // A theme switch pair that did not read back: incomplete, with the
        // differences and whether the previous pair was put back
        // (wpmcp-pro#293). Merged last, so no success field overwrites it.
        $outcome = Rollback_Service::take_outcome();
        if ([] !== $outcome) {
            $earlier = is_array($out['differences'] ?? null) ? $out['differences'] : [];
            $out     = array_merge($out, $outcome);
            $out['differences'] = array_merge($earlier, is_array($outcome['differences'] ?? null) ? $outcome['differences'] : []);
            if (array_key_exists('restored', $out)) {
                $out['restored'] = false;
            }
        }
        return $out;
    }
}
