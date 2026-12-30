<?php

namespace WPMCP\Tools;

use WPMCP\Safety\Rollback_Conflicts;
use WPMCP\Safety\Rollback_Service;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Safety\Undo_Recovery;

if (! defined('ABSPATH')) {
    exit;
}

class Rollback_Operation
{
    /** @return array|\WP_Error */
    public function handle(array $args)
    {
        $operation_id = (string) ($args['operation_id'] ?? '');

        // An id with no undo point is refused as an error naming it (issue
        // #758), so a mistyped or truncated id never reads as "nothing to
        // undo". Every other restored:false carries a warning saying why.
        if (null === Snapshot_Store::get_by_operation($operation_id)) {
            return new \WP_Error('operation_not_found', self::not_found($operation_id));
        }

        // A preview restores nothing: it lists the object, the hash the
        // operation left, the hash now and any conflict (wpmcp-pro#225).
        if (true === ($args['preview'] ?? false)) {
            return Rollback_Service::preview_operation($operation_id, Rollback_Conflicts::mode($args['mode'] ?? null), is_string($args['approval_id'] ?? null) ? $args['approval_id'] : '');
        }

        $restored = Undo_Recovery::wanted(
            static fn (): bool => Rollback_Service::restore_operation($operation_id, Rollback_Conflicts::mode($args['mode'] ?? null), is_string($args['approval_id'] ?? null) ? $args['approval_id'] : '')
        );

        // The caller may not undo it: another
        // user's operation, or one whose undo takes a capability they lack.
        // A refusal, so it goes out as the refusal envelope, not as
        // restored:false.
        $refusal = Rollback_Service::take_refusal();
        if (null !== $refusal) {
            Rollback_Service::take_warnings();
            Rollback_Service::take_refusal_code();
            return $refusal;
        }

        // Non-fatal conflict findings (currently only from db_rows restores:
        // rows that changed, vanished, or were reclaimed since the operation).
        // The restore still succeeded; the caller is told the ground shifted.
        $out = [
            'restored' => $restored,
            'warnings' => Rollback_Service::take_warnings(),
        ];
        // Refused with a warning (already undone, a plugin's dependents, an
        // edit lock, a broken theme pair...): the code says which, and a
        // preview reports the same one (wpmcp-pro#311).
        $code = Rollback_Service::take_refusal_code();
        if ('' !== $code) {
            $out['refusal_code'] = $code;
        }
        // mode non_conflicting met a conflict: nothing was restored, and the
        // object is named (wpmcp-pro#225).
        $skipped = Rollback_Service::take_skipped();
        if ([] !== $skipped) {
            $out['partial']           = true;
            $out                      = Rollback_Service::skipped_result($out, $skipped);
        }
        // A global class delete whose page undo points the history cap
        // pruned: the class is back, those pages are not (wpmcp-pro#765).
        $not_restored = Rollback_Service::take_pages_not_restored();
        if ([] !== $not_restored) {
            $out['partial']            = true;
            $out['pages_not_restored'] = $not_restored;
        }
        // A created post the undo moved to the trash is named (issue #822):
        // restore-post brings it back.
        $trashed = Rollback_Service::take_trashed();
        if ([] !== $trashed) {
            $out['moved_to_trash'] = $trashed;
        }
        // A forced undo names the recovery session holding what it
        // overwrote (wpmcp-pro#225).
        // Types with no "changed since" check: later WPMCP operations were
        // looked for, changes made outside it were not (wordpress-mcp#1913).
        $not_checked = Rollback_Service::take_not_checked();
        if ([] !== $not_checked) {
            $out['outside_changes_not_checked'] = $not_checked;
        }
        // An ordinary undo can be undone as well (wpmcp-pro#574).
        $out      = Undo_Recovery::result($out, $restored);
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

    /** The plain-text refusal for an operation id with no undo point (issue #758). */
    private static function not_found(string $operation_id): string
    {
        if ('' === trim($operation_id)) {
            return 'No operation_id was given: pass the id of the operation to undo (list-operations lists them).';
        }
        if (! wp_is_uuid($operation_id)) {
            return sprintf('No undo point exists for operation %s: it is not an operation id (operation ids are UUIDs). Check the operation_id (list-operations lists them).', $operation_id);
        }
        return sprintf('No undo point exists for operation %s: check the operation_id (list-operations lists them).', $operation_id);
    }
}
