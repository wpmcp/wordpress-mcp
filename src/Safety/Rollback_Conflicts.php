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
 * Any conflict refuses the whole undo; nothing changes. A preview
 * (rollback-operation or rollback-session with preview: true) returns the
 * entries without restoring anything.
 */
final class Rollback_Conflicts
{
    /** The refusal code of an undo that met a conflict. */
    public const REFUSED_CONFLICT = 'rollback_conflict';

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
}
