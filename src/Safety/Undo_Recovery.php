<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional.

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The recovery session of an ordinary undo (wpmcp-pro#574): the state each
 * object had just before the undo, saved as undo points of their own, so a
 * mistaken undo can be undone and is conflict-checked like any other.
 *
 * Only the undo tools ask for one (wanted()). The tools that take back their
 * own failed write call Rollback_Service directly and leave none.
 *
 * Saved only for an object whose undo is compared part by part and whose
 * whole change is in its own snapshot; the rest are named in not_saved. A
 * recovery that cannot be saved never stops the undo.
 */
final class Undo_Recovery
{
    /** Holds the state an undo took away. The object no longer has that state, so later undo checks ignore the row. */
    public const TOOL = 'rollback-recovery';

    /** Saved while a recovery itself was undone: the object has the earlier write again, which later undo checks must see. */
    public const REDO_TOOL = 'rollback-redo-recovery';

    /** Snapshot data keys of changes beside the object itself, which its recovery snapshot would not hold. */
    private const BESIDE = [ Term_Restore::CREATED_KEY, 'compiled_widget_entry', 'network_plugins' ];

    private static bool $wanted = false;

    /** @var array<string, string> Object key ("type:id") => operation id, while the undo runs. */
    private static array $open = [];

    /** @var list<string> */
    private static array $not_saved = [];

    private static string $session = '';

    /**
     * Run an undo that keeps a recovery session.
     *
     * @template T
     * @param callable(): T $undo
     * @return T
     */
    public static function wanted(callable $undo): mixed
    {
        self::$wanted    = true;
        self::$open      = [];
        self::$not_saved = [];
        self::$session   = '';
        try {
            // Saving at the history cap must not prune the undo points being restored.
            return Snapshot_Store::hold_pruning($undo);
        } finally {
            self::$wanted = false;
        }
    }

    /**
     * Save the state of what an undo is about to restore. Called with the
     * objects locked and every refusal decided, before the first write.
     *
     * @param array<array-key, mixed>          $rows    The live undo points to restore.
     * @param array<int, array<string, mixed>> $entries Their conflict entries.
     */
    public static function save(array $rows, array $entries): void
    {
        if (! self::$wanted) {
            return;
        }
        [ $beside, $tool ] = self::read($rows);
        $keys              = [];
        foreach ($entries as $entry) {
            if (in_array($entry['status'] ?? '', [ 'conflict', Rollback_Conflicts::LEGACY, Rollback_Conflicts::MISSING ], true)) {
                continue;
            }
            $type = is_string($entry['object_type'] ?? null) ? $entry['object_type'] : '';
            $id   = is_scalar($entry['object_id'] ?? null) ? $entry['object_id'] : '';
            $key  = $type . ':' . $id;
            if ('unchanged' === ($entry['status'] ?? '') && is_array($entry['restore_keys'] ?? null) && Conflict_State::supports($type, $id) && ! isset($beside[ $key ])) {
                $keys[] = $key;
            } else {
                self::$not_saved[] = $type . ' ' . $id;
            }
        }
        if ([] === $keys) {
            return;
        }
        $made = [];
        $note = static function (string $operation_id) use (&$made): void {
            $made[] = $operation_id;
        };
        try {
            $saved         = Rollback_Conflicts::save_recovery([], $keys, $tool, $note);
            self::$open    = $saved['operations'];
            self::$session = $saved['session_id'];
        } catch (\Throwable $e) {
            array_map([ Snapshot_Store::class, 'delete_operation' ], $made);
            foreach ($keys as $key) {
                self::$not_saved[] = self::name($key);
            }
        }
    }

    /**
     * After the undo, still under its locks: drop the undo points of objects
     * it left as they were, and record on the others what it left, so undoing
     * them is conflict-checked. Also after a failed undo, which may have
     * restored some of its objects.
     */
    public static function settle(): void
    {
        $kept = [];
        foreach (self::$open as $key => $operation_id) {
            if (self::is_unchanged($key, $operation_id)) {
                Snapshot_Store::delete_operation($operation_id);
            } else {
                $kept[ $key ] = $operation_id;
            }
        }
        self::$open = [];
        if ([] === $kept) {
            self::$session = '';
            return;
        }
        try {
            Rollback_Conflicts::seal_recovery([ 'session_id' => self::$session, 'operations' => $kept ]);
        } catch (\Throwable $e) {
            // The undo itself is done. A row without its record counts as one
            // without a fingerprint: only a person's approval restores it.
            return;
        }
    }

    /**
     * An undo tool's result with the recovery session of that undo.
     *
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    public static function result(array $out, bool $restored): array
    {
        if ('' !== self::$session) {
            $out['recovery_session_id'] = self::$session;
        }
        if ($restored && [] !== self::$not_saved) {
            $out['recovery_not_saved'] = self::$not_saved;
        }
        self::$session   = '';
        self::$not_saved = [];
        return $out;
    }

    /**
     * The objects among the rows with a change beside them, and the tool name
     * their recovery is saved under.
     *
     * @param array<array-key, mixed> $rows
     * @return array{0: array<string, true>, 1: string}
     */
    private static function read(array $rows): array
    {
        $beside = [];
        $tool   = self::TOOL;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (in_array($row['tool_name'] ?? '', [ self::TOOL, Rollback_Conflicts::RECOVERY_TOOL ], true)) {
                $tool = self::REDO_TOOL;
            }
            $key      = Rollback_Conflicts::row_key($row);
            $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : null;
            if (null === $snapshot && is_string($row['operation_id'] ?? null)) {
                $snapshot = Snapshot_Store::get_by_operation($row['operation_id'])['snapshot'] ?? null;
            }
            $data = is_array($snapshot) && is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
            $changes = array_filter(array_intersect_key($data, array_flip(self::BESIDE)), static fn (mixed $v): bool => ! in_array($v, [ null, false, [] ], true));
            if (null !== $key && [] !== $changes) {
                $beside[ $key ] = true;
            }
        }
        return [ $beside, $tool ];
    }

    private static function is_unchanged(string $key, string $operation_id): bool
    {
        [ $type, $id ] = array_pad(explode(':', $key, 2), 2, '');
        try {
            $row = Snapshot_Store::get_by_operation($operation_id);
            return is_array($row['snapshot'] ?? null) && [] === Conflict_State::differences($row['snapshot'], $type, 'post' === $type ? (int) $id : $id);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function name(string $key): string
    {
        return implode(' ', explode(':', $key, 2));
    }
}
