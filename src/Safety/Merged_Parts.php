<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What an undo really touches, for the snapshot types whose restore takes
 * back only what their own write changed (wpmcp-pro#1164): a FunnelKit
 * contact's tags and lists or an automation's status, a help desk ticket's
 * thread and fields, a SureCart product's fields. They keep no conflict
 * fingerprint, but each records the state before and after its write, so the
 * parts it changed are known: part name => [ value before, value it left ].
 *
 * Two operations on one object that changed different parts do not meet:
 * either can be undone first, and undoing one leaves the other's change
 * alone. Every answer is null when a snapshot does not tell, and the caller
 * then treats the undo as one of the whole object.
 */
final class Merged_Parts
{
    /** Operations compared per object, at most; with more the answer is null. */
    private const LIMIT = 50;

    /**
     * The parts a snapshot's write changed, or null when its type does not
     * restore part by part or the snapshot does not say.
     *
     * @param array<array-key, mixed>|null $snapshot
     * @return array<string, array{string, string}>|null
     */
    public static function of(?array $snapshot): ?array
    {
        return match ($snapshot['object_type'] ?? null) {
            FunnelKit_Automations_Snapshot::TYPE => FunnelKit_Automations_Snapshot::changed_parts($snapshot),
            Helpdesk_Ticket_Snapshot::TYPE       => Helpdesk_Ticket_Snapshot::changed_parts($snapshot),
            SureCart_Snapshot::TYPE              => SureCart_Snapshot::changed_parts($snapshot),
            default                              => null,
        };
    }

    /**
     * The newest undone operation whose change undoing $rows would bring
     * back: one older than a row, undone after that row was made, that
     * changed a part the row changed too. '' when there is none, null when
     * that cannot be told.
     *
     * @param array<int, array<array-key, mixed>> $rows The object's live rows, each with its snapshot.
     */
    public static function brings_back(array $rows, string $type, int|string $id): ?string
    {
        $newest = [ 0, '' ];
        foreach ($rows as $row) {
            $parts = self::of(self::image($row));
            if (null === $parts) {
                return null;
            }
            $undone = Snapshot_Store::all_undone_since($type, $id, self::int($row['id'] ?? 0), self::str($row['created_at'] ?? ''), self::LIMIT);
            if (count($undone) >= self::LIMIT) {
                return null;
            }
            foreach ($undone as $operation_id) {
                $stored = Snapshot_Store::get_by_operation($operation_id);
                $theirs = self::of(self::image($stored));
                if (null === $theirs) {
                    return null;
                }
                $their_id = self::int($stored['id'] ?? 0);
                if ([] !== array_intersect_key($parts, $theirs) && $their_id > $newest[0]) {
                    $newest = [ $their_id, $operation_id ];
                }
            }
        }

        return $newest[1];
    }

    /**
     * The later operations undoing $rows takes back too: those that changed
     * a part whose last recorded value is again the one $rows left, which is
     * the value the undo replaces. A part left at any other value is not
     * touched by the undo. Null when that cannot be told.
     *
     * @param array<int, array<array-key, mixed>> $rows  The object's live rows, newest first, each with its snapshot.
     * @param array<int, array<string, mixed>>    $later Later live operations, newest first.
     * @return list<string>|null
     */
    public static function taken_back(array $rows, array $later): ?array
    {
        $left = [];
        foreach ($rows as $row) {
            $parts = self::of(self::image($row));
            if (null === $parts) {
                return null;
            }
            foreach ($parts as $part => [ , $value ]) {
                $left[ $part ] ??= $value;
            }
        }

        $writers = [];
        $last    = [];
        foreach ($later as $operation) {
            $operation_id = self::str($operation['operation_id'] ?? '');
            $parts        = self::of(self::image(Snapshot_Store::get_by_operation($operation_id)));
            if (null === $parts) {
                return null;
            }
            foreach (array_intersect_key($parts, $left) as $part => [ , $value ]) {
                $last[ $part ]                      ??= $value;
                $writers[ $part ][ $operation_id ] = true;
            }
        }

        $taken = [];
        foreach ($writers as $part => $operations) {
            if ($last[ $part ] === $left[ $part ]) {
                $taken += $operations;
            }
        }

        return array_values(array_filter(
            array_map(static fn (array $operation): string => self::str($operation['operation_id'] ?? ''), $later),
            static fn (string $operation_id): bool => isset($taken[ $operation_id ])
        ));
    }

    /**
     * The entries of $before and $after that differ, as parts under $prefix.
     *
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     * @return array<string, array{string, string}>
     */
    public static function diff(string $prefix, array $before, array $after): array
    {
        $parts = [];
        foreach (array_keys($before + $after) as $key) {
            $was  = self::value($before, $key);
            $left = self::value($after, $key);
            if ($was !== $left) {
                $parts[ $prefix . $key ] = [ $was, $left ];
            }
        }

        return $parts;
    }

    /** @param array<array-key, mixed> $values */
    private static function value(array $values, int|string $key): string
    {
        return array_key_exists($key, $values) ? Snapshot::serialize([ $values[ $key ] ]) : '';
    }

    /**
     * @param array<array-key, mixed>|null $row
     * @return array<array-key, mixed>|null
     */
    private static function image(?array $row): ?array
    {
        return is_array($row['snapshot'] ?? null) ? $row['snapshot'] : null;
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
