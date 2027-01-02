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
 * Deletes old undo points and their backup files (wpmcp-pro#1172), for a
 * person in wp-admin only. No ability reaches it.
 *
 * Works in batches until done or out of time; run it again for the rest. An
 * undo that is running keeps its undo points: a session undo holds the
 * session's lock (Object_Lock::SESSION), and every other undo claims its rows
 * in one statement, which the DELETE skips.
 *
 * @phpstan-import-type Row from Old_Undo_Points
 */
final class Old_Undo_Points_Deletion
{
    /** Sessions locked and deleted at a time. */
    private const SESSIONS = 50;

    private int $deleted = 0;

    private int $folders_left = 0;

    private float $until = 0.0;

    public function __construct(
        private readonly \wpdb $db,
        private readonly Old_Undo_Points $points,
        private readonly float $seconds = 10.0
    ) {
    }

    /** Whether a job that still runs needs its undo points kept, as Snapshot_Store::prune() asks. */
    public static function is_held(): bool
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- documented in Snapshot_Store::prune().
        return true === apply_filters('wpmcp_snapshot_prune_held', false);
    }

    public function run(): void
    {
        $this->until        = microtime(true) + $this->seconds;
        $this->deleted      = 0;
        $this->folders_left = 0;

        $this->sessions();
        if (! $this->is_out_of_time()) {
            $this->loose();
        }
    }

    /**
     * What run() did, also when it threw.
     *
     * @return array{deleted: int, folders_left: int} Undo points deleted, and backup folders that could not be.
     */
    public function result(): array
    {
        return [ 'deleted' => $this->deleted, 'folders_left' => $this->folders_left ];
    }

    private function is_out_of_time(): bool
    {
        return $this->deleted > 0 && microtime(true) >= $this->until;
    }

    private function sessions(): void
    {
        for ($after = ''; [] !== ($names = $this->points->sessions($after, self::SESSIONS)); $after = $names[ count($names) - 1 ]) {
            $locks = [];
            $free  = [];
            foreach ($names as $name) {
                try {
                    array_push($locks, ...Object_Lock::acquire([ [ Object_Lock::SESSION, $name ] ], 0));
                    $free[] = $name;
                } catch (Object_Locked $e) {
                    unset($e); // Being undone now: it stays.
                }
            }
            try {
                $this->delete_sessions($this->points->still_old($free));
            } finally {
                Object_Lock::release($locks);
            }
            if ($this->is_out_of_time()) {
                return;
            }
        }
    }

    /** @param array<array-key, int> $sessions Session => its number of undo points. */
    private function delete_sessions(array $sessions): void
    {
        $names = array_map('strval', array_keys($sessions));
        if ([] === $names) {
            return;
        }
        // Recorded first: a session cannot be undone as a whole from the
        // moment its first undo point goes.
        Snapshot_Store::record_pruned_sessions($sessions);
        for ($after = 0; [] !== ($page = $this->points->session_page($names, $after)); $after = max(array_column($page, 'id'))) {
            $this->delete($page);
            if ($this->is_out_of_time()) {
                break;
            }
        }
        Snapshot_Store::settle_pruned_sessions($names);
    }

    private function loose(): void
    {
        for ($below = PHP_INT_MAX; [] !== ($page = $this->points->loose_page($below)); $below = min(array_column($page, 'id'))) {
            $gone = $this->delete($this->points->with_groups($page));
            if ($gone > 0) {
                Snapshot_Store::record_pruned_sessions([ Session_Id::SHARED => $gone ]);
            }
            if ($this->is_out_of_time()) {
                return;
            }
        }
    }

    /**
     * Delete these rows, but not one an undo has claimed since, then the
     * backup files of the operations that have no row left.
     *
     * @param list<Row> $rows
     */
    private function delete(array $rows): int
    {
        if ([] === $rows) {
            return 0;
        }
        $ids = array_column($rows, 'id');
        $in  = implode(', ', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- this plugin's own ledger; $in is a list of %d placeholders, all bound here.
        $gone = $this->db->query((string) $this->db->prepare("DELETE FROM %i WHERE id IN ({$in}) AND undo_claim IS NULL", [ Snapshot_Store::table_name(), ...$ids ]));
        if (! is_int($gone)) {
            throw new \RuntimeException('The undo points could not be deleted from the database.');
        }
        $this->deleted += $gone;

        $operations = array_values(array_unique(array_column($rows, 'operation_id')));
        foreach (array_diff($operations, $this->remaining($operations)) as $operation_id) {
            $this->folders_left += File_Backup::remove_backup_dir($operation_id) ? 0 : 1;
        }

        return $gone;
    }

    /**
     * @param non-empty-list<string> $operations
     * @return list<string> Those that still have an undo point.
     */
    private function remaining(array $operations): array
    {
        $in = implode(', ', array_fill(0, count($operations), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- this plugin's own ledger; $in is a list of %s placeholders, all bound here.
        $left = $this->db->get_col((string) $this->db->prepare("SELECT DISTINCT operation_id FROM %i WHERE operation_id IN ({$in})", [ Snapshot_Store::table_name(), ...$operations ]));

        return array_values(array_filter($left, 'is_string'));
    }
}
