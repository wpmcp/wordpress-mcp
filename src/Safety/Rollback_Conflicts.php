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
 * - unchecked: no fingerprint for its type, or the row predates after_hash.
 *   Restored as before, and reported as unchecked, never as conflict-free.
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
            [ $type, $id ]   = $where[ $key ];
            $entries[ $key ] = self::entry($object_rows, $oldest[ $key ], $type, $id);
        }

        return array_values($entries);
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
        if (! Conflict_State::supports($type)) {
            $entry['reason'] = 'no conflict fingerprint exists for this object type';
            return $entry;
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
        $keys    = array_map('strval', array_keys($expected));
        $current = Conflict_State::current($type, $id, $keys);

        $entry['restore_keys']  = $keys;
        $entry['expected_hash'] = Conflict_State::digest($expected);
        $entry['current_hash']  = Conflict_State::digest($current);
        if (self::same($current, $expected)) {
            $entry['status'] = 'unchanged';
            return $entry;
        }

        $row   = $rows[0];
        $later = Snapshot_Store::later_operations($type, $id, self::int($row['id'] ?? 0), self::LATER_LIMIT);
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
            $taken_keys = array_map('strval', array_keys($taken));
            if ($fine && self::same(Conflict_State::current($type, $id, $taken_keys), $taken)) {
                $entry['status']          = 'unchanged';
                $entry['restore_keys']    = $taken_keys;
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

        $entry['status']           = 'conflict';
        $entry['changed']          = array_values(array_filter($keys, static fn (string $k): bool => ($current[ $k ] ?? '') !== ($expected[ $k ] ?? '')));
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
            $entry['reason'] = 'the operation recorded no after-state (it predates conflict checks, or did not complete)';
            return $entry;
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
        return false;
    }

    /**
     * The warning of a non_conflicting undo that skipped objects.
     *
     * @param array<int, array<string, mixed>> $entries
     */
    public static function skipped_note(string $what, array $entries): string
    {
        $conflicts = self::conflicts($entries);
        return sprintf(
            '%s: partial restore. %d object(s) changed since and were skipped (%s); their undo points stay live. Everything else was restored.',
            $what,
            count($conflicts),
            implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']), $conflicts))
        );
    }

    /**
     * The summary the rollback tools return beside the entries.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{checked: int, unchanged: int, conflicts: int, unchecked: int}
     */
    public static function summary(array $entries): array
    {
        $count = static fn (string $status): int => count(array_filter($entries, static fn (array $e): bool => $status === $e['status']));
        return [
            'checked'   => $count('unchanged') + $count('conflict'),
            'unchanged' => $count('unchanged'),
            'conflicts' => $count('conflict'),
            'unchecked' => $count('unchecked'),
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
        $names     = implode(', ', array_map(static fn (array $e): string => self::str($e['object_type']) . ' ' . self::str($e['object_id']), $conflicts));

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
     * of its before-image. An approval given for one binding is refused for
     * any other (Rollback_Approval::consume()).
     *
     * @param array<array-key, mixed>          $rows
     * @param array<int, array<string, mixed>> $entries
     * @return array{objects: array<string, string>, targets: array<string, string>}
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

        return [ 'objects' => $objects, 'targets' => $targets ];
    }

    /**
     * Before a forced undo overwrites conflicting objects, save the state
     * being overwritten as undo points of their own (one recovery session)
     * and read each back to prove it is stored. Kept whatever happens next,
     * so a forced undo can itself be undone.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return array{session_id: string, operations: array<string, string>} Recovery session, object key => operation_id.
     * @throws Mutation_Failed When a recovery snapshot could not be saved or verified; nothing was restored.
     */
    public static function save_recovery(array $entries): array
    {
        $session    = wp_generate_uuid4();
        $operations = [];
        foreach (self::conflicts($entries) as $entry) {
            $type         = self::str($entry['object_type'] ?? '');
            $id           = $entry['object_id'] ?? '';
            $id           = is_int($id) ? $id : self::str($id);
            $operation_id = wp_generate_uuid4();
            $snapshot     = Snapshot::capture($type, $id);
            Snapshot_Store::save($operation_id, $session, $snapshot, self::RECOVERY_TOOL, hash('sha256', (string) wp_json_encode($entry['operation_ids'] ?? [])));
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

        return [ 'session_id' => $session, 'operations' => $operations ];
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
