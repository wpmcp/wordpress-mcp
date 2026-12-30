<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Which objects an undo would restore over a later change (wpmcp-pro#225,
 * #31).
 *
 * For every object a set of ledger rows restores, the fingerprint the newest
 * live row of the set left on it (its after_hash) is compared with the
 * object's fingerprint now (Conflict_State). Several operations on one object
 * in one session are one entry: the newest of them must still be the last
 * thing that touched the object. Each entry is
 *
 * - unchanged: nothing changed it since, or it is already back at the state
 *   the undo restores; the undo loses nothing;
 * - conflict: it changed since (a person, another plugin, or a later WPMCP
 *   operation, listed in later_operations); the undo would overwrite that;
 * - unchecked: no fingerprint exists for its type (anything but posts and
 *   options) and the ledger holds no later operation of another session on
 *   it (one makes it a conflict, ledger_entry()). Restored as before, and
 *   reported as unchecked, never as conflict-free. A build-page undo point is checked on its own terms
 *   (page_build_entry(), wpmcp-pro#326): the page it would delete is a
 *   conflict once it was published or edited since the build;
 * - legacy: an undo point recorded by released 2.0.x (before conflict
 *   fingerprints, at or below Snapshot_Store's legacy floor) of a type that
 *   has one now (wpmcp-pro#293). Historical conflict detection is
 *   unavailable: whether anything changed it since cannot be known, and no
 *   fingerprint is ever made up from the current state to pretend
 *   otherwise. strict refuses with REFUSED_LEGACY, non_conflicting skips
 *   and lists it (its undo point stays live); only force restores it,
 *   with the same approval as a forced restore (Rollback_Approval) bound to
 *   the state the approval was given for, after a verified recovery
 *   snapshot, and the result and the audit log say conflict detection was
 *   unavailable (historical_conflict_checked: false, warning code
 *   LEGACY_WARNING);
 * - missing_fingerprint: the same for an undo point of a type that has a
 *   fingerprint, above the legacy floor, that recorded none (its write did
 *   not complete the record, or the floor is unknown). Handled exactly as
 *   legacy (refused by strict, skipped by non_conflicting, restored only
 *   by an approved or capability force), warning code MISSING_WARNING. The
 *   floor only chooses between the two labels; a missing fingerprint never
 *   allows an ordinary restore, wherever the row sits against the floor;
 * - invalid: an undo point whose fingerprint is malformed or of a format
 *   version this build does not know. Never read as legacy or as
 *   unchecked: every mode, force included, refuses with REFUSED_INVALID.
 *
 * A later operation of the same session by the same user is no conflict for
 * rollback-operation while it is still the last change: undoing to the older
 * before-image takes it back too, as rollback-session would, and the undo
 * says so.
 *
 * Modes: strict (the default) refuses the whole undo on any conflict, and
 * nothing changes. non_conflicting restores only the unchanged and
 * unchecked objects; the conflicting ones are skipped and reported, their
 * undo points stay live, and the result is never reported as a full
 * restore. force restores the conflicting objects too, only with a person's
 * approval or the explicit wpmcp_force_rollback capability
 * (Rollback_Approval), and only after a verified recovery snapshot of the
 * state it overwrites (save_recovery). A preview (preview: true) returns the entries without restoring
 * anything.
 */
final class Rollback_Conflicts
{
    /** The refusal code of an undo that met a conflict. */
    public const REFUSED_CONFLICT = 'rollback_conflict';

    /** The refusal code of an undo of a 2.0.x undo point without a person's approval. */
    public const REFUSED_LEGACY = 'rollback_legacy_approval_required';

    /** The entry status of a 2.0.x undo point (historical conflict detection unavailable). */
    public const LEGACY = 'legacy';

    /** The marker every legacy entry and result carries. */
    public const LEGACY_MARKER = 'historical conflict detection unavailable';

    /** The warning code of a preview or restore that holds legacy entries. */
    public const LEGACY_WARNING = 'legacy_undo_unchecked';

    /** The entry status of an undo point with a malformed or unknown fingerprint. */
    public const INVALID = 'invalid';

    /** A supported type's undo point above the legacy floor with no fingerprint. */
    public const MISSING = 'missing_fingerprint';

    /** The refusal of an ordinary undo of MISSING entries (and no LEGACY ones). */
    public const REFUSED_MISSING = 'rollback_missing_fingerprint_approval_required';

    /** The warning code results, previews and the audit log carry for MISSING entries. */
    public const MISSING_WARNING = 'missing_fingerprint_unchecked';

    /** The marker MISSING entries carry. */
    public const MISSING_MARKER = 'conflict detection unavailable: no fingerprint was recorded';

    /** The refusal code of an undo holding an invalid entry, in every mode. */
    public const REFUSED_INVALID = 'rollback_fingerprint_invalid';

    /** Mode: any conflict refuses the whole undo (the default). */
    public const STRICT = 'strict';

    /** Mode: restore only the objects without a conflict; skip and report the rest. */
    public const NON_CONFLICTING = 'non_conflicting';

    /** Mode: restore over conflicts, with approval and a recovery snapshot first. */
    public const FORCE = 'force';

    public const MODES = [ self::STRICT, self::NON_CONFLICTING, self::FORCE ];

    /** The tool name recovery snapshots of a forced undo are saved under. */
    public const RECOVERY_TOOL = 'rollback-force-recovery';

    /** Later operations listed per conflicting object, at most. */
    private const LATER_LIMIT = 20;

    /**
     * One entry per object the rows restore. $rows are ledger rows (in any
     * order; they are ordered here); undone rows restore nothing and only
     * count as the object's oldest known state.
     *
     * An entry whose undo points all carry a scope (Conflict_State, format
     * 2) compares only the scope keys they cover, and names them in
     * restore_keys: the parts of the object the undo restores. An entry whose
     * newest undo point has only a format 1 fingerprint compares the whole
     * object, as format 1 did, and restores it whole (restore_keys null). One
     * that mixes the two refuses with a reason of its own: the undo points
     * cannot be compared on one footing.
     *
     * @param array<array-key, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function check(array $rows): array
    {
        $rows = array_values(array_filter($rows, 'is_array'));
        usort($rows, static fn (array $a, array $b): int => self::int($b['id'] ?? 0) <=> self::int($a['id'] ?? 0));

        $live   = [];
        $oldest = [];
        $where  = [];
        foreach ($rows as $row) {
            $snapshot = self::snapshot_of($row);
            if (null === $snapshot) {
                continue;
            }
            $type = self::str($snapshot['object_type'] ?? '');
            $id   = $snapshot['object_id'] ?? '';
            $id   = is_int($id) ? $id : self::str($id);
            $key  = $type . ':' . $id;
            $row['snapshot'] = $snapshot;
            // An undone row restores nothing, but may be the oldest state of
            // the object in the set (the no-loss check).
            $oldest[ $key ] = $row;
            $where[ $key ]  = [ $type, $id ];
            if (null !== Snapshot_Store::rolled_back_at($row)) {
                continue;
            }
            $live[ $key ][] = $row;
        }

        $entries = [];
        foreach ($live as $key => $object_rows) {
            [ $type, $id ] = $where[ $key ];
            if (Page_Build_Undo::TYPE === $type) {
                // Later operations on the built page in the same set are
                // checked as the post's own entry, and put back before the
                // page is deleted (wpmcp-pro#326).
                $edits           = $live[ 'post:' . self::str($id) ] ?? [];
                $entries[ $key ] = self::creation_entry(self::page_build_entry($object_rows[0], $id, [] !== $edits && self::int($edits[0]['id'] ?? 0) > self::int($object_rows[0]['id'] ?? 0)), $object_rows[0]);
                continue;
            }
            $entries[ $key ] = self::creation_entry(self::entry($object_rows, $oldest[ $key ], $type, $id), $object_rows[0]);
        }

        return array_values($entries);
    }

    /**
     * The entry of a creation, a conflict when another session changed what
     * it made since: the undo would take that work away with the object
     * (wordpress-mcp#1917). The creating session's own edits go with it.
     *
     * @param array<string, mixed>    $entry
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private static function creation_entry(array $entry, array $row): array
    {
        if ('conflict' === $entry['status']) {
            return $entry;
        }
        $changed  = [];
        $by_hand  = [];
        $snapshot = self::snapshot_of($row) ?? [];
        foreach (Creation_Targets::of($snapshot) as [ $type, $id ]) {
            $later = Snapshot_Store::later_operations($type, $id, self::int($row['id'] ?? 0), self::LATER_LIMIT);
            if ([] !== $later && ! self::only_own_session($row, $later) && (Post_Creation_Snapshot::OBJECT_TYPE === $type || ! self::later_left_nothing($later, $type, $id))) {
                array_push($changed, ...$later);
            } elseif (false === self::as_created([ 'snapshot' => $snapshot ] + $row, $type, $id)) {
                $by_hand[] = $type . ' ' . $id;
            }
        }
        if ([] === $changed && [] !== $by_hand) {
            $entry['status']           = 'conflict';
            $entry['current_hash']     = hash('sha256', 'by hand:' . implode(',', $by_hand));
            $entry['later_operations'] = [];
            $entry['reason']           = sprintf('%s changed since this operation created it, outside WPMCP (a person in an editor, another plugin or a direct write), and undoing the creation would take that away too', implode(', ', $by_hand));
            return $entry;
        }
        if ([] === $changed) {
            // An import's file and post were compared, so it is not one to list in not_checked().
            $entry['creation_checked'] = [] !== Creation_Targets::recorded($snapshot, 'post', self::int($row['object_id'] ?? 0));
            return $entry;
        }
        $entry['status']           = 'conflict';
        $entry['current_hash']     = hash('sha256', 'later:' . implode(',', array_map(static fn (array $op): string => self::str($op['operation_id'] ?? ''), $changed)));
        $entry['later_operations'] = self::later_list($changed);
        $entry['reason']           = 'another session changed what this operation created, and undoing the creation would take that away too; undo the listed operations first, newest first';

        return $entry;
    }

    /**
     * Whether an object still is what its creation left, and the later
     * operations recorded on it after that; null when nothing was recorded
     * to compare.
     *
     * @param array<array-key, mixed> $row The creation's ledger row.
     */
    public static function as_created(array $row, string $type, int|string $id): ?bool
    {
        $snapshot = self::snapshot_of($row) ?? [];
        $expected = Creation_Targets::recorded($snapshot, $type, $id);
        if ([] === $expected) {
            return null;
        }
        $after = max(self::int($row['id'] ?? 0), Creation_Targets::as_of($snapshot, $type, $id));
        foreach (array_reverse(self::later_on_object($type, $id, $after)) as $op) {
            $stored = Snapshot_Store::get_by_operation(self::str($op['operation_id'] ?? ''));
            $scope  = Conflict_State::scope(is_array($stored['snapshot'] ?? null) ? $stored['snapshot'] : []);
            if (null === $scope) {
                return null;
            }
            $expected = array_merge($expected, $scope);
        }
        $expected = self::on_type($expected, $type);

        return self::same(Conflict_State::current($type, $id, array_map('strval', array_keys($expected))), $expected);
    }

    /**
     * The later operations on an object, whichever type they were recorded
     * under (Store_Parts::same_object()), newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function later_on_object(string $type, int|string $id, int $after): array
    {
        $later = Snapshot_Store::later_operations($type, $id, $after, self::LATER_LIMIT);
        foreach (Store_Parts::same_object($type) as $other) {
            $later = array_merge($later, Snapshot_Store::later_operations($other, $id, $after, self::LATER_LIMIT));
        }
        usort($later, static fn (array $a, array $b): int => self::int($b['id'] ?? 0) <=> self::int($a['id'] ?? 0));

        return $later;
    }

    /**
     * Whether $row's session and user later changed, and did not undo,
     * another object of the same order (Store_Parts::order_of()).
     *
     * @param array<array-key, mixed> $row
     */
    private static function session_changed_linked(array $row): bool
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        $order    = Store_Parts::order_of($snapshot);
        if ($order <= 0) {
            return false;
        }
        foreach (Snapshot_Store::list_by_session(self::str($row['session_id'] ?? '')) as $later) {
            if (
                ! is_array($later)
                || self::int($later['id'] ?? 0) <= self::int($row['id'] ?? 0)
                || self::int($later['user_id'] ?? 0) !== self::int($row['user_id'] ?? 0)
                || ! in_array($later['object_type'] ?? '', Store_Parts::TYPES, true)
                || null !== ($later['rolled_back_at'] ?? null)
            ) {
                continue;
            }
            $stored = Snapshot_Store::get_by_operation(self::str($later['operation_id'] ?? ''));
            if (is_array($stored['snapshot'] ?? null) && Store_Parts::order_of($stored['snapshot']) === $order) {
                return true;
            }
        }

        return false;
    }

    /**
     * Expected hashes without the existence keys other types added.
     *
     * @param array<string, string> $expected
     * @return array<string, string>
     */
    private static function on_type(array $expected, string $type): array
    {
        return array_diff_key($expected, array_flip(Store_Parts::same_object($type)));
    }

    /**
     * The entry of a build-page undo point (wpmcp-pro#326). Undoing it
     * deletes the page the build created, so a page published or edited
     * since is a conflict (Page_Build_Undo): strict refuses, non_conflicting
     * skips, and only an approved force deletes it, after a recovery
     * snapshot of the page. A post that reclaimed the id is no conflict a
     * force may override: it is reported unchecked here, and the restore
     * refuses it in every mode (Rollback_Service::restore_refusal()).
     *
     * @param array<array-key, mixed> $row   The live page_build row.
     * @param bool                    $edits Whether the set also restores later operations on the page.
     * @return array<string, mixed>
     */
    private static function page_build_entry(array $row, int|string $id, bool $edits): array
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        $entry    = [
            'object_type'   => Page_Build_Undo::TYPE,
            'object_id'     => $id,
            'operation_ids' => [ self::str($row['operation_id'] ?? '') ],
            'expected_hash' => null,
            'current_hash'  => null,
            'status'        => 'unchecked',
            'restore_keys'  => null,
        ];
        $state = Page_Build_Undo::state($snapshot);
        if (null === $state) {
            $entry['status'] = 'unchanged';
            $entry['reason'] = 'the page is already gone';
            return $entry;
        }
        $entry['expected_hash'] = Page_Build_Undo::recorded_fingerprint($snapshot);
        $entry['current_hash']  = Page_Build_Undo::fingerprint($snapshot);
        if (Page_Build_Undo::RECLAIMED === $state) {
            $entry['reason'] = 'the post at this id is not the page this build created (the id was reclaimed), so the undo leaves it untouched';
            return $entry;
        }
        if ($edits) {
            $entry['status'] = 'unchanged';
            $entry['reason'] = sprintf('the later operations on it in this undo are checked as post %s and put back before the page is deleted', self::str($id));
            return $entry;
        }
        if (Page_Build_Undo::SAME === $state) {
            if (null === $entry['expected_hash']) {
                $entry['reason'] = 'this undo point was recorded before page fingerprints, so only a publish since its creation can be detected; none was';
                return $entry;
            }
            $entry['status'] = 'unchanged';
            return $entry;
        }
        $later                     = Snapshot_Store::later_operations('post', self::int($id), self::int($row['id'] ?? 0), self::LATER_LIMIT);
        $entry['status']           = 'conflict';
        $entry['change']           = Page_Build_Undo::change($state);
        $entry['later_operations'] = self::later_list($later);
        $entry['reason']           = sprintf(
            '%s: the page this build created was %s, so undoing the build would delete it with that change. %s',
            [] === $later ? 'it changed since this operation, outside WPMCP (a person in an editor, another plugin or a direct write)' : 'it changed since this operation; later WPMCP operations on it are listed',
            $entry['change'],
            [] === $later ? 'Mode "force" deletes it once a site manager approves, after saving it as a recovery snapshot.' : 'Undo them first, newest first, or roll back the whole session; mode "force" deletes it once a site manager approves, after saving it as a recovery snapshot.'
        );
        return $entry;
    }

    /**
     * @param array<int, array<array-key, mixed>> $rows   The object's live rows, newest first.
     * @param array<array-key, mixed>             $oldest The object's oldest row in the set.
     * @return array<string, mixed>
     */
    private static function entry(array $rows, array $oldest, string $type, int|string $id): array
    {
        $row   = $rows[0];
        $entry = [
            'object_type'   => $type,
            'object_id'     => $id,
            'operation_ids' => array_map(static fn (array $r): string => self::str($r['operation_id'] ?? ''), $rows),
            'expected_hash' => null,
            'current_hash'  => null,
            'status'        => 'unchecked',
            'restore_keys'  => null,
        ];
        if (! Conflict_State::supports($type, $id)) {
            return self::ledger_entry($entry, $rows, $oldest, $type, $id);
        }
        foreach ($rows as $r) {
            $invalid = self::invalid_reason($r);
            if (null !== $invalid) {
                $entry['status'] = self::INVALID;
                $entry['reason'] = sprintf('undo point %s %s, so it cannot be checked; it is never restored by this build', self::str($r['operation_id'] ?? ''), $invalid);
                return $entry;
            }
        }
        // Terms, users and comments kept no fingerprint before
        // wordpress-mcp#1914; a chain holding such a point is checked
        // through the ledger, as it was.
        if (in_array($type, Conflict_State::PART_TYPES, true)) {
            foreach ($rows as $r) {
                if (null === Conflict_State::scope(is_array($r['snapshot'] ?? null) ? $r['snapshot'] : [])) {
                    return self::ledger_entry($entry, $rows, $oldest, $type, $id);
                }
            }
        }
        // Any live undo point of the object with no fingerprint at all: no
        // ordinary undo applies the chain, whatever else it holds.
        foreach ($rows as $r) {
            if (null === Conflict_State::scope(is_array($r['snapshot'] ?? null) ? $r['snapshot'] : []) && null === Snapshot_Store::after_hash($r)) {
                return self::unverifiable_entry($entry, $rows, $type, $id);
            }
        }

        $scopes = array_map(static fn (array $r): ?array => Conflict_State::scope(is_array($r['snapshot'] ?? null) ? $r['snapshot'] : []), $rows);
        if (null !== $scopes[0]) {
            if (in_array(null, $scopes, true)) {
                $entry['status'] = 'conflict';
                $entry['reason'] = 'its undo points were recorded by two plugin versions (with and without a restoration footprint), so they cannot be checked together; undo the newer operations first, or use force';
                $entry['later_operations'] = [];
                return $entry;
            }
            return self::scoped_entry($entry, $rows, $scopes, $oldest, $type, $id);
        }

        return self::legacy_entry($entry, $row, $oldest, $type, $id);
    }

    /**
     * An entry of a type without a fingerprint. What changed outside WPMCP
     * cannot be known, but the ledger names the later operations on the
     * object: one of another session is a conflict like any other, since the
     * undo would put the older state over it (wordpress-mcp#1913). Those of
     * the same session are taken back with it, and the undo says so; a type
     * that takes back only its own write's parts names those it really takes
     * back (Merged_Parts).
     * An object with no id of its own (0, empty, or the one id every
     * database cleanup shares) names no object two operations have in
     * common, so it stays unchecked.
     *
     * An operation made before another one was undone holds that undone
     * change in its before-image, so undoing it would bring the change
     * back: also a conflict (wordpress-mcp#1914).
     *
     * @param array<string, mixed>                $entry
     * @param array<int, array<array-key, mixed>> $rows   Live rows, newest first.
     * @param array<array-key, mixed>             $oldest The oldest row of the set, undone ones included.
     * @return array<string, mixed>
     */
    private static function ledger_entry(array $entry, array $rows, array $oldest, string $type, int|string $id): array
    {
        $row             = $rows[0];
        $entry['reason'] = in_array($type, Conflict_State::PART_TYPES, true)
            ? 'the undo point was recorded before this object type kept what a write left'
            : 'no conflict fingerprint exists for this object type';
        if (in_array($id, [ 0, '0', '' ], true) || Db_Cleanup_Snapshot::TYPE === $type) {
            return $entry;
        }
        // A type that takes back only its own write's parts is asked about
        // those, for every live row: an undone operation that changed other
        // parts is no conflict, and one in this very set is still one
        // (wpmcp-pro#1164).
        $undone = Merged_Parts::brings_back($rows, $type, $id) ?? self::undone_after($oldest, $type, $id);
        if ('' !== $undone) {
            $entry['status']           = 'conflict';
            $entry['current_hash']     = hash('sha256', 'undone:' . $undone);
            $entry['later_operations'] = [];
            $entry['reason']           = sprintf('operation %s was undone after this one was made, and undoing this one would bring that change back', $undone);
            return $entry;
        }
        $later = Snapshot_Store::later_operations($type, $id, self::int($row['id'] ?? 0), self::LATER_LIMIT);
        if ([] === $later) {
            return $entry;
        }
        $ids = array_map(static fn (array $r): string => self::str($r['operation_id'] ?? ''), $later);
        if (self::only_own_session($row, $later)) {
            $entry['also_takes_back'] = Merged_Parts::taken_back($rows, $later) ?? $ids;
            return $entry;
        }
        if (self::later_left_nothing($later, $type, $id)) {
            return $entry;
        }
        $entry['status']           = 'conflict';
        $entry['current_hash']     = hash('sha256', 'later:' . implode(',', $ids));
        $entry['later_operations'] = self::later_list($later);
        $entry['reason']           = 'later WPMCP operations changed it, and are listed; a change made outside WPMCP cannot be detected for this object type';

        return $entry;
    }

    /**
     * The newest operation on the object older than $oldest that was undone
     * after $oldest was made, or ''. No loss when the object already is as
     * $oldest found it, or is a funnel the undo would only take $oldest's own
     * steps out of (wpmcp-pro#1162). The times have a resolution of one second, so an undo
     * in the very second $oldest was made is not counted.
     *
     * @param array<array-key, mixed> $oldest
     */
    private static function undone_after(array $oldest, string $type, int|string $id): string
    {
        $undone = Snapshot_Store::undone_since($type, $id, self::int($oldest['id'] ?? 0), self::str($oldest['created_at'] ?? ''));
        $image  = self::snapshot_of($oldest);
        if ('' === $undone || null === $image) {
            return '';
        }
        try {
            if (FunnelKit_Funnel_Snapshot::TYPE === $type && FunnelKit_Funnel_Snapshot::only_removes_its_steps($image)) {
                return '';
            }
            return self::is_as_found($image, $type, $id) ? '' : $undone;
        } catch (\Throwable $e) {
            return $undone;
        }
    }

    /**
     * Whether the object is now as a before-image holds it. Terms, users and
     * comments are compared part by part, since their writes keep extra
     * notes in the snapshot; any other type must match exactly.
     *
     * @param array<array-key, mixed> $image
     */
    private static function is_as_found(array $image, string $type, int|string $id): bool
    {
        if (in_array($type, Conflict_State::PART_TYPES, true) && ! in_array($type, Row_Parts::TYPES, true)) {
            return [] === Conflict_State::differences($image, $type, $id);
        }
        return Snapshot::serialize(self::bare($image)) === Snapshot::serialize(Snapshot::capture($type, $id));
    }

    /**
     * A snapshot without the scope recorded in it after the capture.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<array-key, mixed>
     */
    private static function bare(array $snapshot): array
    {
        if (is_array($snapshot['data'] ?? null)) {
            unset($snapshot['data'][ Conflict_State::SCOPE_KEY ]);
        }
        return $snapshot;
    }

    /**
     * Whether the later operations left the object as they found it: the
     * oldest one's before-image equals the object now (an enrollment of
     * somebody already enrolled, or an edit put back since). Anything that
     * cannot be read or compared counts as a change.
     *
     * @param array<int, array<string, mixed>> $later Newest first.
     */
    private static function later_left_nothing(array $later, string $type, int|string $id): bool
    {
        $first = $later[ count($later) - 1 ] ?? null;
        if (null === $first || count($later) >= self::LATER_LIMIT) {
            return false;
        }
        try {
            $row    = Snapshot_Store::get_by_operation(self::str($first['operation_id'] ?? ''));
            $before = is_array($row) ? self::snapshot_of($row) : null;
            return null !== $before && self::is_as_found($before, $type, $id);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * An entry checked by scope: each key the undo points cover must still
     * hold what the newest of them that covers it left.
     *
     * @param array<string, mixed>                   $entry
     * @param array<int, array<array-key, mixed>>    $rows   Newest first.
     * @param array<int, array<string, string>|null> $scopes Per row.
     * @param array<array-key, mixed>                $oldest
     * @return array<string, mixed>
     */
    private static function scoped_entry(array $entry, array $rows, array $scopes, array $oldest, string $type, int|string $id): array
    {
        $expected = [];
        foreach (array_reverse($scopes) as $scope) {
            $expected = array_merge($expected, (array) $scope);
        }
        $restored = array_map('strval', array_keys($expected));
        $expected = Conflict_State::still_expected($type, $id, $expected);
        $keys     = array_map('strval', array_keys($expected));
        $current  = Conflict_State::current($type, $id, $keys);

        $entry['restore_keys']  = $restored;
        $entry['expected_hash'] = Conflict_State::digest($expected);
        $entry['current_hash']  = Conflict_State::digest($current);
        if (self::same($current, $expected)) {
            $entry['status'] = 'unchanged';
            return $entry;
        }
        // A deleted user is never brought back, so nothing can be lost.
        if ('user' === $type && false === get_userdata((int) $id)) {
            $entry['status'] = 'unchanged';
            $entry['reason'] = 'the user was deleted since, and an undo does not bring one back';
            return $entry;
        }

        $row   = $rows[0];
        $later = self::later_on_object($type, $id, self::int($row['id'] ?? 0));
        // Only the same session's own later operations, by the same user,
        // changed it, and nothing else did after them: undoing to this
        // operation's before-image takes them back too, exactly as
        // rollback-session would, and overwrites no one else's work.
        if (self::only_own_session($row, $later)) {
            $taken = $expected;
            $fine  = true;
            foreach (array_reverse($later) as $op) {
                $stored = Snapshot_Store::get_by_operation(self::str($op['operation_id'] ?? ''));
                $scope  = Conflict_State::scope(is_array($stored['snapshot'] ?? null) ? $stored['snapshot'] : []);
                if (null === $scope) {
                    $fine = false;
                    break;
                }
                $taken = array_merge($taken, $scope);
            }
            $taken      = self::on_type($taken, $type);
            $taken_all  = array_map('strval', array_keys($taken));
            $taken      = Conflict_State::still_expected($type, $id, $taken);
            $taken_keys = array_map('strval', array_keys($taken));
            if ($fine && self::same(Conflict_State::current($type, $id, $taken_keys), $taken)) {
                $entry['status']          = 'unchanged';
                $entry['restore_keys']    = $taken_all;
                $entry['expected_hash']   = Conflict_State::digest($taken);
                $entry['also_takes_back'] = array_map(static fn (array $r): string => self::str($r['operation_id'] ?? ''), $later);
                return $entry;
            }
        }

        // Already back at the state the oldest undo point found: the undo
        // loses nothing, whatever happened in between.
        $before = Conflict_State::before(is_array($oldest['snapshot'] ?? null) ? $oldest['snapshot'] : [], $keys);
        if (self::same($current, $before)) {
            $entry['status'] = 'unchanged';
            $entry['reason'] = 'it is already at the state the undo restores';
            return $entry;
        }

        $changed = array_values(array_filter($keys, static fn (string $k): bool => ($current[ $k ] ?? '') !== ($expected[ $k ] ?? '')));
        if (Store_Parts::moved_by_link($changed) && self::session_changed_linked($row)) {
            $entry['reason'] = 'the same session later changed an order, booking, membership or subscription linked to it, which can move its status; whether someone else moved it too cannot be told';
            return $entry;
        }

        $entry['status']           = 'conflict';
        $entry['changed']          = $changed;
        $entry['later_operations'] = self::later_list($later);
        $entry['reason']           = [] === $later
            ? 'it changed since this operation, outside WPMCP (a person in an editor, another plugin or a direct write)'
            : 'it changed since this operation; later WPMCP operations on it are listed';

        return $entry;
    }

    /**
     * An entry whose newest undo point predates scopes and has a format 1
     * whole-object fingerprint (or none): compared, and restored, as format
     * 1 did.
     *
     * @param array<string, mixed>    $entry
     * @param array<array-key, mixed> $row
     * @param array<array-key, mixed> $oldest
     * @return array<string, mixed>
     */
    private static function legacy_entry(array $entry, array $row, array $oldest, string $type, int|string $id): array
    {
        $expected = Snapshot_Store::after_hash($row);
        if (null === $expected) {
            return self::unverifiable_entry($entry, [ $row ], $type, $id);
        }
        $current                = (string) Conflict_State::legacy_fingerprint($type, $id);
        $entry['expected_hash'] = $expected;
        $entry['current_hash']  = $current;
        if (hash_equals($expected, $current)) {
            $entry['status'] = 'unchanged';
            return $entry;
        }

        $later = Snapshot_Store::later_operations($type, $id, self::int($row['id'] ?? 0), self::LATER_LIMIT);
        $newest = $later[0]['after_hash'] ?? null;
        if (self::only_own_session($row, $later) && is_string($newest) && hash_equals($newest, $current)) {
            $entry['status']          = 'unchanged';
            $entry['expected_hash']   = $newest;
            $entry['also_takes_back'] = array_map(static fn (array $r): string => self::str($r['operation_id'] ?? ''), $later);
            return $entry;
        }

        $before = Snapshot_Store::before_hash($oldest);
        if (null !== $before && hash_equals($before, $current)) {
            $entry['status'] = 'unchanged';
            $entry['reason'] = 'it is already at the state the undo restores';
            return $entry;
        }

        $entry['status']           = 'conflict';
        $entry['later_operations'] = self::later_list($later);
        $entry['reason']           = ([] === $later
            ? 'it changed since this operation, outside WPMCP (a person in an editor, another plugin or a direct write)'
            : 'it changed since this operation; later WPMCP operations on it are listed')
            . '. This undo point was recorded before restoration footprints, so the whole object was compared';

        return $entry;
    }

    /**
     * An entry for undo points with no fingerprint: none is compared, none
     * is made up, and expected_hash stays null. Labelled LEGACY when one of
     * them predates the legacy floor (recorded by released 2.0.x), MISSING
     * otherwise, and MISSING when the floor cannot be read; the label never
     * changes how the entry is handled. current_hash is the object's state
     * now, recorded only so an approval can be bound to it (binding());
     * differences lists what the restore would change now, against the
     * oldest undo point (the state the restore lands on).
     *
     * @param array<string, mixed>                $entry
     * @param array<int, array<array-key, mixed>> $rows Newest first.
     * @return array<string, mixed>
     */
    private static function unverifiable_entry(array $entry, array $rows, string $type, int|string $id): array
    {
        $legacy = false;
        foreach ($rows as $r) {
            if (null === Snapshot_Store::after_hash($r) && true === Snapshot_Store::predates_legacy_floor($r)) {
                $legacy = true;
                break;
            }
        }
        $oldest                      = $rows[ count($rows) - 1 ];
        $snapshot                    = is_array($oldest['snapshot'] ?? null) ? $oldest['snapshot'] : [];
        $entry['status']             = $legacy ? self::LEGACY : self::MISSING;
        $entry['conflict_detection'] = 'unavailable';
        $entry['historical_conflict_checked'] = false;
        $entry['marker']             = $legacy ? self::LEGACY_MARKER : self::MISSING_MARKER;
        $entry['current_hash']       = Conflict_State::fingerprint($type, $id);
        $entry['differences']        = Conflict_State::differences($snapshot, $type, $id);
        $entry['reason']             = $legacy
            ? 'this undo point was recorded by WPMCP 2.0.x, before conflict fingerprints, so whether anything changed the object since cannot be checked; restoring it needs a person\'s approval (mode force), and differences lists what it would change now'
            : 'an undo point of this object recorded no conflict fingerprint (its write did not complete the record), so whether anything changed the object since cannot be checked; restoring it needs a person\'s approval (mode force), and differences lists what it would change now';
        if (null === Snapshot_Store::predates_legacy_floor($oldest)) {
            $entry['legacy_floor'] = 'unknown';
        }

        return $entry;
    }

    /**
     * Why a ledger row's fingerprint cannot be read, or null when it is
     * absent or sound: a restoration footprint whose format version this
     * build does not know or whose shape is broken, or an after_hash that is
     * set but not a 64 character hash.
     *
     * @param array<array-key, mixed> $row
     */
    private static function invalid_reason(array $row): ?string
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        $data     = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        if (array_key_exists(Conflict_State::SCOPE_KEY, $data) && null === Conflict_State::scope($snapshot)) {
            $raw     = $data[ Conflict_State::SCOPE_KEY ];
            $version = is_array($raw) && is_scalar($raw['v'] ?? null) ? (string) $raw['v'] : '?';
            return sprintf('carries a restoration footprint of an unsupported or malformed format (version %s)', $version);
        }
        $after = $row['after_hash'] ?? null;
        if (null !== $after && '' !== $after && null === Snapshot_Store::after_hash($row)) {
            return 'carries a malformed fingerprint';
        }

        return null;
    }

    /**
     * The invalid entries (malformed or unknown fingerprints).
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    public static function invalid(array $entries): array
    {
        return array_values(array_filter($entries, static fn (array $e): bool => self::INVALID === $e['status']));
    }

    /**
     * The refusal of any undo holding an invalid entry.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function invalid_refusal(string $what, array $entries): \WP_Error
    {
        $invalid = self::invalid($entries);

        return new \WP_Error(
            self::REFUSED_INVALID,
            sprintf(
                '%s refused: %d object(s) (%s) have an undo point whose conflict fingerprint is malformed or of a format this version does not know, so it cannot be checked. Nothing was changed, in any mode. %s',
                $what,
                count($invalid),
                implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']), $invalid)),
                implode(' ', array_map(static fn (array $e): string => ucfirst(self::str($e['reason'] ?? '')) . '.', $invalid))
            ),
            [ 'status' => 409, 'invalid' => $invalid, 'summary' => self::summary($entries) ]
        );
    }

    /**
     * The object keys a non_conflicting undo skips: conflicts and legacy
     * entries.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, true>
     */
    public static function skip_keys(array $entries): array
    {
        $keys = self::conflict_keys($entries);
        foreach (self::unverifiable($entries) as $entry) {
            $keys[ self::str($entry['object_type']) . ':' . self::str($entry['object_id']) ] = true;
        }
        return $keys;
    }

    /**
     * The warning of a non_conflicting undo that skipped unverifiable
     * entries.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function legacy_skipped_note(string $what, array $entries): string
    {
        $unverifiable = self::unverifiable($entries);
        return sprintf(
            '%s: %s: %d object(s) have undo points without a conflict fingerprint (%s): conflict detection unavailable, so they were skipped and their undo points stay live. Restoring them needs mode "force" and a person\'s approval.',
            implode(', ', self::warning_codes($unverifiable)),
            $what,
            count($unverifiable),
            self::labelled($unverifiable)
        );
    }

    /**
     * The unverifiable entries: LEGACY (released 2.0.x) and MISSING (no
     * fingerprint recorded), handled alike.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    public static function unverifiable(array $entries): array
    {
        return array_values(array_filter($entries, static fn (array $e): bool => in_array($e['status'], [ self::LEGACY, self::MISSING ], true)));
    }

    /**
     * The warning codes for entries or statuses: LEGACY_WARNING for legacy,
     * MISSING_WARNING for missing_fingerprint.
     *
     * @param array<array-key, mixed> $items Entries, or statuses.
     * @return array<int, string>
     */
    public static function warning_codes(array $items): array
    {
        $codes = [];
        foreach ($items as $item) {
            $status = is_array($item) ? ($item['status'] ?? '') : $item;
            if (self::LEGACY === $status) {
                $codes[ self::LEGACY_WARNING ] = true;
            } elseif (self::MISSING === $status) {
                $codes[ self::MISSING_WARNING ] = true;
            }
        }
        return array_keys($codes);
    }

    /**
     * "post 12 (legacy), option x (missing_fingerprint)".
     *
     * @param array<int, array<string, mixed>> $entries
     */
    private static function labelled(array $entries): string
    {
        return implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']) . ' (' . self::str($e['status']) . ')', $entries));
    }

    /**
     * The refusal of an ordinary (strict) undo that holds unverifiable
     * entries: nothing is restored. REFUSED_LEGACY when any is legacy,
     * REFUSED_MISSING otherwise.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function legacy_refusal(string $what, array $entries): \WP_Error
    {
        $unverifiable = self::unverifiable($entries);
        $legacy       = [] !== array_filter($unverifiable, static fn (array $e): bool => self::LEGACY === $e['status']);

        return new \WP_Error(
            $legacy ? self::REFUSED_LEGACY : self::REFUSED_MISSING,
            sprintf(
                '%s refused: %d object(s) (%s) have undo points without a conflict fingerprint (%s), so historical conflict detection is unavailable: whether anything changed them since cannot be checked, and an ordinary rollback never restores them. Nothing was changed. To proceed: preview: true lists them and what a restore would change now; mode "non_conflicting" restores everything else and skips them; to restore them, if the user wants it, repeat with mode "force" to ask a site manager to approve it in wp-admin, and once approved repeat with the approval_id. The current state is saved first as a recovery session.',
                $what,
                count($unverifiable),
                self::labelled($unverifiable),
                $legacy ? 'recorded by WPMCP 2.0.x, before conflict fingerprints' : 'their write did not complete the record'
            ),
            [ 'status' => 409, 'legacy' => $unverifiable, 'conflicts' => self::conflicts($entries), 'summary' => self::summary($entries), 'conflict_detection' => 'unavailable', 'historical_conflict_checked' => false, 'warning_codes' => self::warning_codes($unverifiable) ]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $later
     * @return array<int, array<string, mixed>>
     */
    private static function later_list(array $later): array
    {
        return array_map(static fn (array $r): array => [
            'operation_id' => self::str($r['operation_id'] ?? ''),
            'tool_name'    => self::str($r['tool_name'] ?? ''),
            'user_id'      => self::int($r['user_id'] ?? 0),
            'created_at'   => self::str($r['created_at'] ?? ''),
        ], $later);
    }

    /**
     * Whether every later live operation on the object belongs to $row's
     * session and user.
     *
     * @param array<array-key, mixed>           $row
     * @param array<int, array<string, mixed>> $later Newest first.
     */
    private static function only_own_session(array $row, array $later): bool
    {
        if ([] === $later || count($later) >= self::LATER_LIMIT) {
            return false;
        }
        foreach ($later as $op) {
            if (self::str($op['session_id'] ?? '') !== self::str($row['session_id'] ?? '') || self::int($op['user_id'] ?? 0) !== self::int($row['user_id'] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The scope keys each object's restore is limited to (restore_keys of
     * its entry), keyed "type:id"; an object missing here, or with null, is
     * restored whole.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, array<int, string>|null>
     */
    public static function restore_keys(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $keys = $entry['restore_keys'] ?? null;
            $out[ self::str($entry['object_type'] ?? '') . ':' . self::str($entry['object_id'] ?? '') ] = is_array($keys) ? array_values(array_map(static fn (mixed $k): string => self::str($k), $keys)) : null;
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<array-key, mixed>|null
     */
    private static function snapshot_of(array $row): ?array
    {
        if (is_array($row['snapshot'] ?? null)) {
            return $row['snapshot'];
        }
        try {
            return Snapshot::unserialize(self::str($row['before_blob'] ?? ''));
        } catch (\RuntimeException $e) {
            return null;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    public static function conflicts(array $entries): array
    {
        return array_values(array_filter($entries, static fn (array $e): bool => 'conflict' === $e['status']));
    }

    /**
     * The objects ("type id") an undo puts back without being able to see
     * changes made outside WPMCP. Creations and files are left out: their
     * restore looks at the object itself first.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return list<string>
     */
    public static function not_checked(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $type = self::str($entry['object_type'] ?? '');
            if ('unchecked' === $entry['status'] && true === ($entry['creation_checked'] ?? null)) {
                continue;
            }
            if ('unchecked' === $entry['status'] && ! str_ends_with($type, '_create') && ! in_array($type, [ Page_Build_Undo::TYPE, File_Write_Snapshot::TYPE ], true)) {
                $out[] = trim($type . ' ' . self::str($entry['object_id'] ?? ''));
            }
        }
        return $out;
    }

    /** The mode a caller asked for: an unknown value reads as strict. */
    public static function mode(mixed $value): string
    {
        $mode = is_string($value) ? strtolower(trim($value)) : '';
        return in_array($mode, self::MODES, true) ? $mode : self::STRICT;
    }

    /**
     * The object keys ("type:id") of the conflicting entries.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, true>
     */
    public static function conflict_keys(array $entries): array
    {
        $keys = [];
        foreach (self::conflicts($entries) as $entry) {
            $keys[ self::str($entry['object_type']) . ':' . self::str($entry['object_id']) ] = true;
        }
        return $keys;
    }

    /**
     * The key ("type:id") of the object a ledger row restores, or null.
     *
     * @param array<array-key, mixed> $row
     */
    public static function row_key(array $row): ?string
    {
        $snapshot = self::snapshot_of($row);
        if (null === $snapshot) {
            return null;
        }
        $id = $snapshot['object_id'] ?? '';
        return self::str($snapshot['object_type'] ?? '') . ':' . (is_int($id) ? (string) $id : self::str($id));
    }

    /**
     * The ledger rows a non_conflicting undo leaves alone: every row of a
     * conflicting object, and every creation row covering a conflicting
     * post (undoing the creation would trash the post with the later edit).
     *
     * @param array<mixed>        $rows
     * @param array<string, true> $keys conflict_keys().
     * @return array<int, array<string, mixed>>
     */
    public static function without_conflicts(array $rows, array $keys): array
    {
        $kept = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            if (! self::conflicts_with($row, $keys)) {
                $kept[] = $row;
            }
        }
        return $kept;
    }

    /**
     * Whether a ledger row touches a conflicting object, directly or as the
     * creation of a conflicting post.
     *
     * @param array<string, mixed> $row
     * @param array<string, true>  $keys
     */
    private static function conflicts_with(array $row, array $keys): bool
    {
        $key = self::row_key($row);
        if (null !== $key && isset($keys[ $key ])) {
            return true;
        }
        $snapshot = self::snapshot_of($row) ?? [];
        if (Post_Creation_Snapshot::OBJECT_TYPE === ($snapshot['object_type'] ?? null)) {
            foreach (Post_Creation_Snapshot::post_ids($snapshot) as $post_id) {
                if (isset($keys[ 'post:' . $post_id ])) {
                    return true;
                }
            }
        }
        // Deleting the built page would take a conflicting edit of it along.
        if (Page_Build_Undo::TYPE === ($snapshot['object_type'] ?? null) && isset($keys[ 'post:' . Page_Build_Undo::post_id($snapshot) ])) {
            return true;
        }
        return false;
    }

    /**
     * The warning of a non_conflicting undo that skipped objects.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param bool                             $restores_rest Whether anything is left to restore.
     */
    public static function skipped_note(string $what, array $entries, bool $restores_rest): string
    {
        $conflicts = self::conflicts($entries);
        return sprintf(
            $restores_rest
                ? '%s: partial restore. %d object(s) changed since and were skipped (%s); their undo points stay live. Everything else was restored.'
                : '%s: nothing was restored. %d object(s) changed since and were skipped (%s); their undo points stay live.',
            $what,
            count($conflicts),
            implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']), $conflicts))
        );
    }

    /**
     * The summary the rollback tools return beside the entries.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{checked: int, unchanged: int, conflicts: int, unchecked: int, legacy: int, missing_fingerprint: int, invalid: int}
     */
    public static function summary(array $entries): array
    {
        $count = static fn (string $status): int => count(array_filter($entries, static fn (array $e): bool => $status === $e['status']));
        return [
            'checked'   => $count('unchanged') + $count('conflict'),
            'unchanged' => $count('unchanged'),
            'conflicts' => $count('conflict'),
            'unchecked' => $count('unchecked'),
            'legacy'    => $count(self::LEGACY),
            'missing_fingerprint' => $count(self::MISSING),
            'invalid'   => $count(self::INVALID),
        ];
    }

    /**
     * The refusal of an undo that met conflicts.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function refusal(string $what, array $entries): \WP_Error
    {
        $conflicts = self::conflicts($entries);
        $names     = implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']) . (isset($e['change']) ? ': ' . self::str($e['change']) : ''), $conflicts));

        return new \WP_Error(
            self::REFUSED_CONFLICT,
            sprintf(
                '%s refused: %d object(s) changed since (%s), and undoing would overwrite those later changes. Nothing was changed. Re-read the current state; preview: true lists the conflicts.',
                $what,
                count($conflicts),
                $names
            ),
            [ 'status' => 409, 'conflicts' => $conflicts, 'summary' => self::summary($entries) ]
        );
    }

    /**
     * The warnings for entries whose undo also takes back later operations
     * of the same session.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, string>
     */
    public static function take_back_notes(string $operation_id, array $entries): array
    {
        $notes = [];
        foreach ($entries as $entry) {
            $back = $entry['also_takes_back'] ?? [];
            if (! is_array($back) || [] === $back) {
                continue;
            }
            $notes[] = sprintf(
                'operation %s: undoing it also takes back the later operations of the same session on %s %s (%s), since its snapshot predates them.',
                $operation_id,
                self::str($entry['object_type']),
                self::str($entry['object_id']),
                implode(', ', array_map(static fn (mixed $id): string => self::str($id), $back))
            );
        }

        return $notes;
    }

    /**
     * Whether two key => hash maps hold the same pairs, in any order.
     *
     * @param array<string, string> $a
     * @param array<string, string> $b
     */
    private static function same(array $a, array $b): bool
    {
        ksort($a, SORT_STRING);
        ksort($b, SORT_STRING);
        return $a === $b;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * What a forced undo is bound to: every conflicting object with its
     * fingerprint now, and every live undo point it would apply with a hash
     * of its before-image. An undo with legacy entries also binds each of
     * them (under `legacy`, present only then) with its state now and the
     * differences the restore would make: the preview the person approved.
     * An approval given for one binding is refused for any other
     * (Rollback_Approval::consume()), so a legacy object that changed after
     * the approval refuses the restore.
     *
     * @param array<array-key, mixed>          $rows
     * @param array<int, array<string, mixed>> $entries
     * @return array{objects: array<string, string>, targets: array<string, string>, legacy?: array<string, array{status: string, current_hash: string, differences: array<int, string>}>}
     */
    public static function binding(array $rows, array $entries): array
    {
        $objects = [];
        foreach (self::conflicts($entries) as $entry) {
            $objects[ self::str($entry['object_type'] ?? '') . ':' . self::str($entry['object_id'] ?? '') ] = self::str($entry['current_hash'] ?? '');
        }
        ksort($objects, SORT_STRING);
        $targets = [];
        foreach ($rows as $row) {
            if (! is_array($row) || null !== Snapshot_Store::rolled_back_at($row)) {
                continue;
            }
            $targets[ self::str($row['operation_id'] ?? '') ] = hash('sha256', is_array($row['snapshot'] ?? null) ? Snapshot::serialize($row['snapshot']) : '');
        }
        ksort($targets, SORT_STRING);
        $binding = [ 'objects' => $objects, 'targets' => $targets ];
        $legacy  = [];
        foreach (self::unverifiable($entries) as $entry) {
            $differences = is_array($entry['differences'] ?? null) ? array_values(array_map(static fn (mixed $k): string => self::str($k), $entry['differences'])) : [];
            sort($differences, SORT_STRING);
            $legacy[ self::str($entry['object_type'] ?? '') . ':' . self::str($entry['object_id'] ?? '') ] = [
                'status'       => self::str($entry['status'] ?? ''),
                'current_hash' => self::str($entry['current_hash'] ?? ''),
                'differences'  => $differences,
            ];
        }
        if ([] !== $legacy) {
            ksort($legacy, SORT_STRING);
            $binding['legacy'] = $legacy;
        }

        return $binding;
    }

    /**
     * Before a forced undo overwrites conflicting objects (or restores
     * legacy ones), save the state being overwritten as undo points of
     * their own (one recovery session)
     * and read each back to prove it is stored. Kept whatever happens next,
     * so a forced undo can itself be undone.
     *
     * @param array<int, array<string, mixed>> $entries
     * @param array<int, string>               $also Further object keys ("type:id") to save.
     * @param (callable(string): void)|null    $note Told each operation id before it is saved.
     * @return array{session_id: string, operations: array<string, string>} Recovery session, object key => operation_id.
     * @throws Mutation_Failed When a recovery snapshot could not be saved or verified; nothing was restored.
     */
    public static function save_recovery(array $entries, array $also = [], string $tool = self::RECOVERY_TOOL, ?callable $note = null): array
    {
        $session    = wp_generate_uuid4();
        $operations = [];
        $covered    = [];
        foreach (array_merge(self::conflicts($entries), self::unverifiable($entries)) as $entry) {
            $covered[ self::str($entry['object_type'] ?? '') . ':' . self::str($entry['object_id'] ?? '') ] = true;
        }
        // Objects saved with them although they need no force of their own:
        // the other half of a theme switch pair, so the recovery session
        // holds a valid pair (wpmcp-pro#293).
        foreach ($also as $key) {
            if (! isset($covered[ $key ])) {
                [ $type, $id ] = array_pad(explode(':', $key, 2), 2, '');
                $entries[]     = [ 'object_type' => $type, 'object_id' => $id, 'operation_ids' => [], 'status' => 'conflict' ];
            }
        }
        foreach (array_merge(self::conflicts($entries), self::unverifiable($entries)) as $entry) {
            foreach (self::overwritten($entry) as [ $type, $id ]) {
                if (isset($operations[ $type . ':' . (string) $id ])) {
                    continue;
                }
                $operation_id = wp_generate_uuid4();
                $snapshot     = Snapshot::capture($type, $id);
                if (null !== $note) {
                    $note($operation_id);
                }
                Snapshot_Store::save($operation_id, $session, $snapshot, $tool, hash('sha256', (string) wp_json_encode($entry['operation_ids'] ?? [])));
                $stored = Snapshot_Store::get_by_operation($operation_id);
                if (null === $stored || ! is_array($stored['snapshot'] ?? null) || Snapshot::serialize($stored['snapshot']) !== Snapshot::serialize($snapshot)) {
                    throw new Mutation_Failed(sprintf(
                        'The forced undo was not started: the recovery snapshot of %s %s could not be verified. Nothing was restored.',
                        esc_html($type),
                        esc_html((string) $id)
                    ));
                }
                $operations[ $type . ':' . (string) $id ] = $operation_id;
            }
        }
        // The two theme option recovery rows are linked as a theme switch
        // pair (Theme_Switch_Snapshot), so undoing either restores both.
        if (isset($operations['option:template'], $operations['option:stylesheet'])) {
            foreach ([ 'template' => 'stylesheet', 'stylesheet' => 'template' ] as $name => $other) {
                $stored = Snapshot_Store::get_by_operation($operations[ 'option:' . $name ]);
                if (! is_array($stored) || ! is_array($stored['snapshot'] ?? null)) {
                    throw new Mutation_Failed(sprintf('The forced undo was not started: the %s recovery snapshot could not be read back to link it to its theme switch partner. Nothing was restored.', esc_html($name)));
                }
                $linked = $stored['snapshot'];
                $data   = is_array($linked['data'] ?? null) ? $linked['data'] : [];
                $data['theme_switch_partner'] = $operations[ 'option:' . $other ];
                $linked['data'] = $data;
                Snapshot_Store::update_snapshot($operations[ 'option:' . $name ], $linked, self::str($stored['object_ref'] ?? ''));
            }
            // Both links are read back before anything is restored: a
            // recovery that would not restore a valid pair aborts the force.
            foreach ([ 'template' => 'stylesheet', 'stylesheet' => 'template' ] as $name => $other) {
                $stored = Snapshot_Store::get_by_operation($operations[ 'option:' . $name ]);
                $data   = is_array($stored) && is_array($stored['snapshot'] ?? null) && is_array($stored['snapshot']['data'] ?? null) ? $stored['snapshot']['data'] : [];
                if (($data['theme_switch_partner'] ?? null) !== $operations[ 'option:' . $other ]) {
                    throw new Mutation_Failed(sprintf('The forced undo was not started: the %s recovery snapshot is not linked to its theme switch partner, so undoing the recovery could split the pair. Nothing was restored.', esc_html($name)));
                }
            }
        }

        return [ 'session_id' => $session, 'operations' => $operations ];
    }

    /**
     * The objects a forced undo of an entry overwrites, to save first: the
     * object itself, or, for a creation, every object its undo takes away.
     * A page build-page made is saved as a post, so undoing the recovery
     * brings it back (wpmcp-pro#326).
     *
     * @param array<string, mixed> $entry
     * @return list<array{0: string, 1: int|string}>
     */
    private static function overwritten(array $entry): array
    {
        $type = self::str($entry['object_type'] ?? '');
        $id   = $entry['object_id'] ?? '';
        $id   = is_int($id) ? $id : self::str($id);
        $out = Page_Build_Undo::TYPE === $type ? [ [ 'post', self::int($id) ] ] : [];
        foreach (is_array($entry['operation_ids'] ?? null) ? $entry['operation_ids'] : [] as $operation_id) {
            $row = Snapshot_Store::get_by_operation(self::str($operation_id));
            foreach (Creation_Targets::of(null === $row ? [] : self::snapshot_of($row) ?? []) as $target) {
                if (Post_Creation_Snapshot::OBJECT_TYPE !== $target[0] && ! in_array($target, $out, true)) {
                    $out[] = $target;
                }
            }
        }
        return [] === $out ? [ [ $type, $id ] ] : $out;
    }

    /**
     * After the forced undo, record on each recovery row the state the undo
     * left, so undoing the recovery (bringing the overwritten edits back) is
     * conflict-checked like any other undo.
     *
     * @param array{session_id: string, operations: array<string, string>} $recovery
     */
    public static function seal_recovery(array $recovery): void
    {
        foreach ($recovery['operations'] as $key => $operation_id) {
            [ $type, $id ] = array_pad(explode(':', $key, 2), 2, '');
            Conflict_State::record_after($operation_id, $type, 'post' === $type ? (int) $id : $id);
        }
    }
}
