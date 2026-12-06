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
     * @param array<array-key, mixed> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function check(array $rows): array
    {
        $rows = array_values(array_filter($rows, 'is_array'));
        usort($rows, static fn (array $a, array $b): int => self::int($b['id'] ?? 0) <=> self::int($a['id'] ?? 0));

        $entries = [];
        $oldest  = [];
        foreach ($rows as $row) {
            $snapshot = self::snapshot_of($row);
            if (null === $snapshot) {
                continue;
            }
            $type = self::str($snapshot['object_type'] ?? '');
            $id   = $snapshot['object_id'] ?? '';
            $id   = is_int($id) ? $id : self::str($id);
            $key  = $type . ':' . $id;
            // An undone row restores nothing, but may be the oldest state of
            // the object in the set (the no-loss check below).
            $oldest[ $key ] = $row;
            if (null !== Snapshot_Store::rolled_back_at($row)) {
                continue;
            }
            if (! isset($entries[ $key ])) {
                $entries[ $key ] = self::entry($row, $type, $id);
                continue;
            }
            $ids                                = is_array($entries[ $key ]['operation_ids']) ? $entries[ $key ]['operation_ids'] : [];
            $ids[]                              = self::str($row['operation_id'] ?? '');
            $entries[ $key ]['operation_ids'] = $ids;
        }

        // An object already back at the state the oldest undo point found
        // loses nothing to the undo: no conflict, whatever happened between.
        foreach ($entries as $key => $entry) {
            $before = Snapshot_Store::before_hash($oldest[ $key ] ?? []);
            if ('conflict' !== $entry['status'] || null === $before || ! hash_equals($before, self::str($entry['current_hash']))) {
                continue;
            }
            $entries[ $key ]['status'] = 'unchanged';
            $entries[ $key ]['reason'] = 'it is already at the state the undo restores';
            unset($entries[ $key ]['later_operations']);
        }

        return array_values($entries);
    }

    /**
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>
     */
    private static function entry(array $row, string $type, int|string $id): array
    {
        $entry = [
            'object_type'   => $type,
            'object_id'     => $id,
            'operation_ids' => [ self::str($row['operation_id'] ?? '') ],
            'expected_hash' => null,
            'current_hash'  => null,
            'status'        => 'unchecked',
        ];
        if (! Conflict_State::supports($type)) {
            $entry['reason'] = 'no conflict fingerprint exists for this object type';
            return $entry;
        }
        $expected = Snapshot_Store::after_hash($row);
        if (null === $expected) {
            $entry['reason'] = 'the operation recorded no after-state (it predates conflict checks, or did not complete)';
            return $entry;
        }
        $current                = (string) Conflict_State::fingerprint($type, $id);
        $entry['expected_hash'] = $expected;
        $entry['current_hash']  = $current;
        if (hash_equals($expected, $current)) {
            $entry['status'] = 'unchanged';
            return $entry;
        }

        $later = Snapshot_Store::later_operations($type, $id, self::int($row['id'] ?? 0), self::LATER_LIMIT);
        // Only the same session's own later operations, by the same user,
        // changed it, and nothing else did after them: undoing to this
        // operation's before-image takes them back too, exactly as
        // rollback-session would, and overwrites no one else's work.
        if (self::only_own_session_since($row, $later, $current)) {
            $entry['status']          = 'unchanged';
            $entry['expected_hash']   = self::str($later[0]['after_hash'] ?? '');
            $entry['also_takes_back'] = array_map(static fn (array $r): string => self::str($r['operation_id'] ?? ''), $later);
            return $entry;
        }

        $entry['status']           = 'conflict';
        $entry['later_operations'] = array_map(static fn (array $r): array => [
            'operation_id' => self::str($r['operation_id'] ?? ''),
            'tool_name'    => self::str($r['tool_name'] ?? ''),
            'user_id'      => self::int($r['user_id'] ?? 0),
            'created_at'   => self::str($r['created_at'] ?? ''),
        ], $later);
        $entry['reason'] = [] === $later
            ? 'it changed since this operation, outside WPMCP (a person in an editor, another plugin or a direct write)'
            : 'it changed since this operation; later WPMCP operations on it are listed';

        return $entry;
    }

    /**
     * Whether every later live operation on the object belongs to $row's
     * session and user, and the newest of them is still the last change.
     *
     * @param array<array-key, mixed>           $row
     * @param array<int, array<string, mixed>> $later Newest first.
     */
    private static function only_own_session_since(array $row, array $later, string $current): bool
    {
        if ([] === $later || count($later) >= self::LATER_LIMIT) {
            return false;
        }
        foreach ($later as $op) {
            if (self::str($op['session_id'] ?? '') !== self::str($row['session_id'] ?? '') || self::int($op['user_id'] ?? 0) !== self::int($row['user_id'] ?? 0)) {
                return false;
            }
        }
        $newest = $later[0]['after_hash'] ?? null;

        return is_string($newest) && hash_equals($newest, $current);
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
