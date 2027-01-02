<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; what may be deleted must be read live.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the interpolated fragments are literals and placeholder lists; every value is bound.

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The undo points older than a cut-off time that may be deleted together
 * (wpmcp-pro#1172). The preview and the deletion both read them here, so they
 * cannot disagree about which ones they mean.
 *
 * The units are those of Snapshot_Store::prune():
 * - a named session is old once its newest undo point is, and is taken whole;
 *   one that reaches over the cut-off is kept whole;
 * - each catch-all undo point stands alone, except that a linked undo group
 *   (a global class delete, a theme switch, linked translations) is kept whole
 *   when any part of it is newer than the cut-off.
 *
 * Undo points an undo holds right now are never listed. Blobs are read one
 * at a time and rows in pages, so a large history costs no memory.
 *
 * @phpstan-type Row array{id: int, operation_id: string, session_id: string}
 */
final class Old_Undo_Points
{
    /** Rows read at a time. */
    public const PAGE = 200;

    /** The parts of one linked group are written by one request, so never further apart than this. */
    private const GROUP_SPAN = DAY_IN_SECONDS;

    /** The cut-off as the ledger stores times. */
    private readonly string $before;

    /** @var list<int>|null */
    private ?array $kept = null;

    public function __construct(private readonly \wpdb $db, private readonly int $cutoff)
    {
        $this->before = gmdate('Y-m-d H:i:s', $cutoff);
    }

    public function summary(): Old_Undo_Points_Summary
    {
        $named = $this->row(
            'SELECT COUNT(*) AS units, SUM(n) AS points, SUM(ids) AS ids FROM (SELECT COUNT(*) AS n, SUM(id) AS ids FROM %i WHERE session_id NOT IN (%s, %s) GROUP BY session_id HAVING MAX(created_at) < %s AND COUNT(undo_claim) = 0) AS old_sessions',
            [ Snapshot_Store::table_name(), ...Snapshot_Store::LOOSE_SESSIONS, $this->before ]
        );
        [ $where, $values ] = $this->loose();
        $loose              = $this->row("SELECT COUNT(*) AS points, SUM(id) AS ids FROM %i WHERE {$where}", [ Snapshot_Store::table_name(), ...$values ]);

        return new Old_Undo_Points_Summary(
            self::int($named['points'] ?? 0) + self::int($loose['points'] ?? 0),
            self::int($named['units'] ?? 0),
            hash('sha256', (string) wp_json_encode([ $this->before, $named, $loose ]))
        );
    }

    /**
     * Old named sessions after $after, in name order.
     *
     * @return list<string>
     */
    public function sessions(string $after, int $limit): array
    {
        return $this->column(
            'SELECT session_id FROM %i WHERE session_id > %s AND session_id NOT IN (%s, %s) GROUP BY session_id HAVING MAX(created_at) < %s AND COUNT(undo_claim) = 0 ORDER BY session_id LIMIT %d',
            [ Snapshot_Store::table_name(), $after, ...Snapshot_Store::LOOSE_SESSIONS, $this->before, $limit ]
        );
    }

    /**
     * Those of $sessions that are old now, each with its number of undo points.
     *
     * @param list<string> $sessions
     * @return array<array-key, int>
     */
    public function still_old(array $sessions): array
    {
        if ([] === $sessions) {
            return [];
        }
        $rows = $this->rows(
            'SELECT session_id, COUNT(*) AS n FROM %i WHERE session_id IN (' . self::marks($sessions, '%s') . ') AND session_id NOT IN (%s, %s) GROUP BY session_id HAVING MAX(created_at) < %s AND COUNT(undo_claim) = 0',
            [ Snapshot_Store::table_name(), ...$sessions, ...Snapshot_Store::LOOSE_SESSIONS, $this->before ]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[ self::text($row['session_id'] ?? '') ] = self::int($row['n'] ?? 0);
        }

        return $out;
    }

    /**
     * One page of the undo points of old sessions, oldest first.
     *
     * @param non-empty-list<string> $sessions
     * @return list<Row>
     */
    public function session_page(array $sessions, int $after_id): array
    {
        return self::ledger_rows($this->rows(
            'SELECT id, operation_id, session_id FROM %i WHERE session_id IN (' . self::marks($sessions, '%s') . ') AND id > %d AND created_at < %s AND undo_claim IS NULL ORDER BY id LIMIT %d',
            [ Snapshot_Store::table_name(), ...$sessions, $after_id, $this->before, self::PAGE ]
        ));
    }

    /**
     * One page of old catch-all undo points, newest first: the head of a
     * linked group is its newest row, so the group is met by its head.
     *
     * @return list<Row>
     */
    public function loose_page(int $below_id): array
    {
        [ $where, $values ] = $this->loose();

        return self::ledger_rows($this->rows(
            "SELECT id, operation_id, session_id FROM %i WHERE {$where} AND id < %d ORDER BY id DESC LIMIT %d",
            [ Snapshot_Store::table_name(), ...$values, $below_id, self::PAGE ]
        ));
    }

    /**
     * The page with the rest of every linked group it reaches into.
     *
     * @param list<Row> $page
     * @return list<Row>
     */
    public function with_groups(array $page): array
    {
        if ([] === $page) {
            return [];
        }
        $ids     = array_column($page, 'id');
        $heads   = $this->column(
            'SELECT id FROM %i WHERE id IN (' . self::marks($ids, '%d') . ') AND ' . self::HEADS,
            [ Snapshot_Store::table_name(), ...$ids, Snapshot_Store::LINKED_GROUP_TYPE, Snapshot_Store::LINKED_GROUP_TOOL ]
        );
        $known   = array_fill_keys($ids, true);
        [ $where, $values ] = $this->loose();
        foreach (array_chunk($this->linked_to($heads), self::PAGE) as $linked) {
            $rest = self::ledger_rows($this->rows(
                "SELECT id, operation_id, session_id FROM %i WHERE {$where} AND operation_id IN (" . self::marks($linked, '%s') . ')',
                [ Snapshot_Store::table_name(), ...$values, ...$linked ]
            ));
            foreach ($rest as $row) {
                if (! isset($known[ $row['id'] ])) {
                    $known[ $row['id'] ] = true;
                    $page[]              = $row;
                }
            }
        }

        return $page;
    }

    /**
     * Those of $operation_ids whose undo points are old.
     *
     * @param list<string> $operation_ids
     * @return list<string>
     */
    public function old_operations(array $operation_ids): array
    {
        if ([] === $operation_ids) {
            return [];
        }
        $rows = self::ledger_rows($this->rows(
            'SELECT id, operation_id, session_id FROM %i WHERE operation_id IN (' . self::marks($operation_ids, '%s') . ') AND created_at < %s AND undo_claim IS NULL',
            [ Snapshot_Store::table_name(), ...$operation_ids, $this->before ]
        ));
        $named = array_values(array_unique(array_filter(array_column($rows, 'session_id'), static fn (string $id): bool => ! Snapshot_Store::is_loose_session($id))));
        $old   = $this->still_old($named);
        $kept  = array_fill_keys($this->kept(), true);
        $out   = [];
        foreach ($rows as $row) {
            if (Snapshot_Store::is_loose_session($row['session_id']) ? ! isset($kept[ $row['id'] ]) : isset($old[ $row['session_id'] ])) {
                $out[ $row['operation_id'] ] = $row['operation_id'];
            }
        }

        return array_values($out);
    }

    /** Rows that can link others: global class writes, options (a theme switch names its theme, not the option) and links of translations. */
    private const HEADS = "(object_type IN (%s, 'option') OR tool_name = %s)";

    /**
     * The WHERE of old catch-all rows, and its values.
     *
     * @return array{0: literal-string, 1: list<string|int>}
     */
    private function loose(): array
    {
        $kept = $this->kept();

        return [
            'session_id IN (%s, %s) AND created_at < %s AND undo_claim IS NULL' . ([] === $kept ? '' : ' AND id NOT IN (' . self::marks($kept, '%d') . ')'),
            [ ...Snapshot_Store::LOOSE_SESSIONS, $this->before, ...$kept ],
        ];
    }

    /**
     * Old catch-all rows that stay, because their linked group reaches over the cut-off.
     *
     * @return list<int>
     */
    private function kept(): array
    {
        if (null !== $this->kept) {
            return $this->kept;
        }
        $heads = $this->column(
            'SELECT id FROM %i WHERE session_id IN (%s, %s) AND created_at >= %s AND created_at < %s AND ' . self::HEADS,
            [ Snapshot_Store::table_name(), ...Snapshot_Store::LOOSE_SESSIONS, $this->before, gmdate('Y-m-d H:i:s', $this->cutoff + self::GROUP_SPAN), Snapshot_Store::LINKED_GROUP_TYPE, Snapshot_Store::LINKED_GROUP_TOOL ]
        );
        $kept = [];
        foreach (array_chunk($this->linked_to($heads), self::PAGE) as $linked) {
            $ids = $this->column(
                'SELECT id FROM %i WHERE session_id IN (%s, %s) AND created_at < %s AND operation_id IN (' . self::marks($linked, '%s') . ')',
                [ Snapshot_Store::table_name(), ...Snapshot_Store::LOOSE_SESSIONS, $this->before, ...$linked ]
            );
            array_push($kept, ...array_map('intval', $ids));
        }

        return $this->kept = $kept;
    }

    /**
     * The operations the given rows link, reading one blob at a time.
     *
     * @param list<string> $head_ids
     * @return list<string>
     */
    private function linked_to(array $head_ids): array
    {
        $linked = [];
        foreach ($head_ids as $id) {
            $blob = $this->column('SELECT before_blob FROM %i WHERE id = %d', [ Snapshot_Store::table_name(), (int) $id ])[0] ?? '';
            foreach (Snapshot_Store::linked_operation_ids($blob) as $operation_id) {
                $linked[ $operation_id ] = $operation_id;
            }
        }

        return array_values($linked);
    }

    /**
     * @param array<mixed>   $values
     * @param literal-string $mark
     * @return literal-string
     */
    private static function marks(array $values, string $mark): string
    {
        return implode(', ', array_fill(0, count($values), $mark));
    }

    /**
     * @param literal-string   $sql
     * @param list<string|int> $values
     * @return list<array<array-key, mixed>>
     */
    private function rows(string $sql, array $values): array
    {
        $rows = $this->db->get_results((string) $this->db->prepare($sql, $values), ARRAY_A);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * @param literal-string   $sql
     * @param list<string|int> $values
     * @return array<array-key, mixed>
     */
    private function row(string $sql, array $values): array
    {
        return $this->rows($sql, $values)[0] ?? [];
    }

    /**
     * @param literal-string   $sql
     * @param list<string|int> $values
     * @return list<string>
     */
    private function column(string $sql, array $values): array
    {
        return array_values(array_filter($this->db->get_col((string) $this->db->prepare($sql, $values)), 'is_string'));
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     * @return list<Row>
     */
    private static function ledger_rows(array $rows): array
    {
        return array_map(static fn (array $row): array => [
            'id'           => self::int($row['id'] ?? 0),
            'operation_id' => self::text($row['operation_id'] ?? ''),
            'session_id'   => self::text($row['session_id'] ?? ''),
        ], $rows);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
