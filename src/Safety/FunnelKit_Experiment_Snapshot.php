<?php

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
 */
final class FunnelKit_Experiment_Snapshot
{
    public const TYPE = 'funnelkit_experiment';

    /** The control step meta FunnelKit keeps an experiment's run state in. */
    public const META_KEY = '_experiment_status';

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'bwf_ab_experiments';
    }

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

    /** $snapshot with the state its write left, read now. */
    public static function with_after(array $snapshot): array
    {
        if (self::TYPE !== ($snapshot['object_type'] ?? null)) {
            return $snapshot;
        }
        $data             = (array) ($snapshot['data'] ?? []);
        $data['after']    = self::state((int) ($snapshot['object_id'] ?? 0));
        $snapshot['data'] = $data;
        return $snapshot;
    }

    /**
     * Record the state a write left into its stored snapshot, so the undo
     * takes back only what that write changed. Called right after the write.
     */
    public static function record(string $operation_id): void
    {
        $stored = '' === $operation_id ? null : Snapshot_Store::get_by_operation($operation_id);
        if (! is_array($stored['snapshot'] ?? null) || self::TYPE !== ($stored['snapshot']['object_type'] ?? null)) {
            return;
        }
        Snapshot_Store::update_snapshot($operation_id, self::with_after((array) $stored['snapshot']));
    }

    /** Whether the current user may put an experiment back. */
    public static function may_restore(): bool
    {
        return current_user_can('manage_woocommerce') && FunnelKit_Funnel_Snapshot::current_user_may_edit_funnels();
    }

    /**
     * Put the experiment back. Returns a warning naming what was left as it
     * is, or null.
     */
    public static function restore(array $snapshot): ?string
    {
        $data   = (array) ($snapshot['data'] ?? []);
        $id     = (int) ($snapshot['object_id'] ?? 0);
        $before = $data['before'] ?? null;
        if ($id <= 0 || empty($data['exists']) || ! is_array($before)) {
            return null;
        }
        if (! self::may_restore()) {
            throw new Mutation_Failed('Rollback refused: restoring a FunnelKit A/B experiment requires the "manage_woocommerce" capability and FunnelKit\'s own permission to edit funnels.');
        }
        $after = $data['after'] ?? null;
        if (! is_array($after)) {
            return sprintf('FunnelKit experiment %d was left as it is: this operation did not record what it changed.', $id);
        }
        $now = self::state($id);
        if (null === $now) {
            return sprintf('FunnelKit experiment %d was deleted since the write and was not restored.', $id);
        }
        if ($now !== $after) {
            return sprintf('FunnelKit experiment %d was left as it is: it was changed since the write (status now %s).', $id, (string) ($now['row']['status'] ?? ''));
        }
        if ($now === $before) {
            return null;
        }

        self::write_row($id, (array) $before['row']);
        self::write_meta((int) ($before['row']['control'] ?? 0), (array) $before['meta']);
        return null;
    }

    // -----------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------

    /**
     * The experiment's row, verbatim, and its control step's meta, or null
     * when FunnelKit's table or the row is missing.
     *
     * @return array{row: array<string, ?string>, meta: array{exists: bool, values: list<mixed>}}|null
     */
    private static function state(int $experiment_id): ?array
    {
        global $wpdb;

        if ($experiment_id <= 0 || ! self::table_exists()) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read live around a write.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $experiment_id), ARRAY_A);
        if (! is_array($row)) {
            return null;
        }
        return [ 'row' => $row, 'meta' => self::meta((int) ($row['control'] ?? 0)) ];
    }

    /** @return array{exists: bool, values: list<mixed>} */
    private static function meta(int $step_id): array
    {
        if ($step_id <= 0) {
            return [ 'exists' => false, 'values' => [] ];
        }
        return [
            'exists' => metadata_exists('post', $step_id, self::META_KEY),
            'values' => array_values((array) get_post_meta($step_id, self::META_KEY, false)),
        ];
    }

    /** @param array<string, ?string> $row */
    private static function write_row(int $id, array $row): void
    {
        global $wpdb;

        unset($row['id']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; the captured row set back raw, NULL columns included.
        if (false === $wpdb->update(self::table(), $row, [ 'id' => $id ])) {
            throw new Mutation_Failed('Could not restore a FunnelKit A/B experiment: ' . esc_html($wpdb->last_error));
        }
    }

    /** @param array{exists?: bool, values?: list<mixed>} $meta */
    private static function write_meta(int $step_id, array $meta): void
    {
        if ($step_id <= 0) {
            return;
        }
        delete_post_meta($step_id, self::META_KEY);
        if (empty($meta['exists'])) {
            return;
        }
        foreach ((array) ($meta['values'] ?? []) as $value) {
            add_post_meta($step_id, self::META_KEY, wp_slash($value));
        }
    }

    private static function table_exists(): bool
    {
        global $wpdb;

        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- probing a third-party table's live shape; nothing to cache.
        $columns = $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', self::table()));
        $wpdb->suppress_errors($suppress);
        return [] !== (array) $columns;
    }
}
