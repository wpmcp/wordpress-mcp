<?php

declare(strict_types=1);

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * FunnelKit A/B experiment snapshots (issue #1627, part of #1480), keyed by
 * the experiment id.
 *
 * Funnel Builder Pro has start and pause routes but no route back to draft,
 * and starting changes more than the status: BWFABT_Experiment::start() sets
 * status and, the first time, date_started, appends to the activity JSON
 * column, on a first start resets the stats (last_reset_date), and sets the
 * control step's _experiment_status post meta ('' while started,
 * 'not_active' otherwise); stop() sets status, activity and the same meta.
 * So 'funnelkit_experiment' captures the experiment's whole row in
 * {prefix}bwf_ab_experiments verbatim, and that meta (whether it exists, and
 * its values).
 *
 * The write records the state it left ('after', record()), so an undo takes
 * back only that write: the row and the meta go back exactly only while both
 * are still as the write left them. An experiment changed since (a winner
 * declared, traffic edited, started again) is left as it is and named in the
 * warning.
 *
 * The row is written back raw rather than through FunnelKit, whose own save
 * and status changes log activity and update the meta again; a restore must
 * do neither. Restoring takes what the experiment writes take:
 * manage_woocommerce, and FunnelKit's own funnel write access, the check its
 * experiment routes go through.
 *
 * @phpstan-type Meta array{exists: bool, values: list<mixed>}
 * @phpstan-type State array{row: array<string, ?string>, meta: Meta}
 */
final class FunnelKit_Experiment_Snapshot
{
    public const TYPE = 'funnelkit_experiment';

    /** The control step meta FunnelKit keeps an experiment's run state in. */
    public const META_KEY = '_experiment_status';

    /** Whether the last restore() put the experiment back (wordpress-mcp#1652). */
    private static bool $last_restored = true;

    public static function table(): string
    {
        return self::db()->prefix . 'bwf_ab_experiments';
    }

    /** @return array{object_type: string, object_id: int, data: array{exists: bool, before: State|null}} */
    public static function capture(int $experiment_id): array
    {
        $state = self::state($experiment_id);
        return [
            'object_type' => self::TYPE,
            'object_id'   => $experiment_id,
            'data'        => [
                'exists' => null !== $state,
                'before' => $state,
            ],
        ];
    }

    /**
     * $snapshot with the state its write left, read now.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<array-key, mixed>
     */
    public static function with_after(array $snapshot): array
    {
        if (self::TYPE !== ($snapshot['object_type'] ?? null)) {
            return $snapshot;
        }
        $data             = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $data['after']    = self::state(self::id($snapshot));
        $snapshot['data'] = $data;
        return $snapshot;
    }

    /**
     * Record the state a write left into its stored snapshot, so the undo
     * takes back only what that write changed. Called right after the write.
     */
    public static function record(string $operation_id): void
    {
        $stored   = '' === $operation_id ? null : Snapshot_Store::get_by_operation($operation_id);
        $snapshot = is_array($stored) && is_array($stored['snapshot'] ?? null) ? $stored['snapshot'] : null;
        if (null === $snapshot || self::TYPE !== ($snapshot['object_type'] ?? null)) {
            return;
        }
        Snapshot_Store::update_snapshot($operation_id, self::with_after($snapshot));
    }

    /** Whether the current user may put an experiment back. */
    public static function may_restore(): bool
    {
        return current_user_can('manage_woocommerce') && FunnelKit_Funnel_Snapshot::current_user_may_edit_funnels();
    }

    /**
     * Whether the most recent restore() put the experiment back (or found
     * it already as it was before the write). False when it left the
     * experiment as it is: Rollback_Service then keeps the undo point live
     * instead of recording it as undone (wordpress-mcp#1652).
     */
    public static function last_restored(): bool
    {
        return self::$last_restored;
    }

    /**
     * Why restoring $snapshot would leave the experiment as it is, read
     * only, or null when restore() would put it back. Rollback_Service asks
     * this before it claims the undo point (wordpress-mcp#1652), so an
     * experiment changed since the write (stopped, a winner declared,
     * started again) refuses the undo and the undo point stays live: once
     * the later change is undone, this one can be undone too. Fails closed
     * on a snapshot it cannot read.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function refusal(array $snapshot): ?string
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $id   = self::id($snapshot);
        if ($id <= 0 || true !== ($data['exists'] ?? null)) {
            return null;
        }
        if (null === self::as_state($data['before'] ?? null)) {
            return sprintf('FunnelKit experiment %d was left as it is: its snapshot could not be read.', $id);
        }
        $after = self::as_state($data['after'] ?? null);
        if (null === $after) {
            return sprintf('FunnelKit experiment %d was left as it is: this operation did not record what it changed.', $id);
        }
        $now = self::state($id);
        if (null === $now) {
            return sprintf('FunnelKit experiment %d was deleted since the write and was not restored.', $id);
        }
        if ($now !== $after) {
            return sprintf('FunnelKit experiment %d was left as it is: it was changed since the write (status now %s). Undo the later changes to it first, newest first, then undo this one.', $id, $now['row']['status'] ?? '');
        }
        return null;
    }

    /**
     * Put the experiment back. Returns a warning naming what was left as it
     * is, or null. last_restored() says which.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function restore(array $snapshot): ?string
    {
        self::$last_restored = false;
        $data   = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $id     = self::id($snapshot);
        if ($id <= 0 || true !== ($data['exists'] ?? null)) {
            self::$last_restored = true;
            return null;
        }
        if (! self::may_restore()) {
            throw new Mutation_Failed('Rollback refused: restoring a FunnelKit A/B experiment requires the "manage_woocommerce" capability and FunnelKit\'s own permission to edit funnels.');
        }
        // Fails closed: rechecked here, under the undo's lock, so a restore
        // reached without the pre-claim check still writes nothing over a
        // later change.
        $refused = self::refusal($snapshot);
        if (null !== $refused) {
            return $refused;
        }
        $before = self::as_state($data['before'] ?? null);
        $now    = self::state($id);
        if (null !== $before && $now !== $before) {
            self::write_row($id, $before['row']);
            self::write_meta(absint($before['row']['control'] ?? 0), $before['meta']);
        }
        self::$last_restored = true;
        return null;
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * The experiment's row, verbatim, and its control step's meta, or null
     * when FunnelKit's table or the row is missing.
     *
     * @return State|null
     */
    private static function state(int $experiment_id): ?array
    {
        if ($experiment_id <= 0 || ! self::table_exists()) {
            return null;
        }
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read live around a write.
        $raw = $db->get_row($db->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $experiment_id), ARRAY_A);
        if (! is_array($raw)) {
            return null;
        }
        $row = self::cells($raw);
        return [ 'row' => $row, 'meta' => self::meta(absint($row['control'] ?? 0)) ];
    }

    /**
     * A row as column => string, NULL kept.
     *
     * @param array<array-key, mixed> $raw
     * @return array<string, ?string>
     */
    private static function cells(array $raw): array
    {
        $row = [];
        foreach ($raw as $column => $value) {
            $row[ (string) $column ] = null === $value ? null : (is_scalar($value) ? (string) $value : '');
        }
        return $row;
    }

    /** @return Meta */
    private static function meta(int $step_id): array
    {
        if ($step_id <= 0) {
            return [ 'exists' => false, 'values' => [] ];
        }
        $values = get_post_meta($step_id, self::META_KEY, false);
        return [
            'exists' => metadata_exists('post', $step_id, self::META_KEY),
            'values' => is_array($values) ? array_values($values) : [],
        ];
    }

    /**
     * A stored state read back, or null when it is not one.
     *
     * @return State|null
     */
    private static function as_state(mixed $value): ?array
    {
        if (! is_array($value) || ! is_array($value['row'] ?? null) || ! is_array($value['meta'] ?? null)) {
            return null;
        }
        $values = $value['meta']['values'] ?? [];
        return [
            'row'  => self::cells($value['row']),
            'meta' => [ 'exists' => true === ($value['meta']['exists'] ?? null), 'values' => is_array($values) ? array_values($values) : [] ],
        ];
    }

    /** @param array<array-key, mixed> $snapshot */
    private static function id(array $snapshot): int
    {
        $id = $snapshot['object_id'] ?? 0;
        return is_numeric($id) ? (int) $id : 0;
    }

    /** @param array<string, ?string> $row */
    private static function write_row(int $id, array $row): void
    {
        $db = self::db();
        unset($row['id']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; the captured row set back raw, NULL columns included.
        if (false === $db->update(self::table(), $row, [ 'id' => $id ])) {
            throw new Mutation_Failed('Could not restore a FunnelKit A/B experiment: ' . esc_html($db->last_error));
        }
    }

    /** @param Meta $meta */
    private static function write_meta(int $step_id, array $meta): void
    {
        if ($step_id <= 0) {
            return;
        }
        delete_post_meta($step_id, self::META_KEY);
        if (! $meta['exists']) {
            return;
        }
        foreach ($meta['values'] as $value) {
            add_post_meta($step_id, self::META_KEY, wp_slash($value));
        }
    }

    private static function table_exists(): bool
    {
        $db       = self::db();
        $suppress = $db->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- probing a third-party table's live shape; nothing to cache.
        $columns = $db->get_col($db->prepare('SHOW COLUMNS FROM %i', self::table()));
        $db->suppress_errors($suppress);
        return [] !== $columns;
    }

    private static function db(): \wpdb
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }
        return $db;
    }
}
