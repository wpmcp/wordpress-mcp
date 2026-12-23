<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

use WPMCP\Tools\Redirects\Redirect_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Redirects, CRM rows and Amelia rows as comparable parts (wordpress-mcp#1915),
 * for Conflict_State: `row:<table>:<id>:<column>` for the object's own row and
 * each row that belongs to it (a list membership, a working day),
 * `col:<column>` for a redirect.
 *
 * Three kinds of column are never compared:
 *  - counters and results the plugin writes by itself (hits, scores, calendar
 *    ids): an undo leaves them as they are;
 *  - timestamps: put back only when nobody else changed the row;
 *  - a CRM row's status and trash time: Crm_Rows_Snapshot decides those, so a
 *    person's opt-out is kept and named, never a reason to refuse the rest.
 */
final class Row_Parts
{
    public const TYPES = [ 'redirect', Crm_Rows_Snapshot::TYPE, Amelia_Rows_Snapshot::TYPE ];

    private const STAMPS = [ 'created_at', 'updated_at', 'created' ];

    private const COUNTERS = [
        // Redirects.
        'hits', 'last_hit_at',
        // FluentCRM.
        'last_activity', 'total_points', 'life_time_value', 'ip', 'latitude', 'longitude', 'recipients_count',
        // MailPoet.
        'confirmed_ip', 'confirmed_at', 'last_subscribed_at', 'count_confirmations', 'unsubscribe_token', 'link_token',
        'engagement_score', 'engagement_score_updated_at', 'last_engagement_at', 'woocommerce_synced_at', 'email_count',
        'last_sending_at', 'last_open_at', 'last_click_at', 'last_purchase_at', 'last_page_view_at',
        'last_confirmation_email_sent_at', 'segments_count', 'average_engagement_score', 'average_engagement_score_updated_at',
        'time_zone', 'time_zone_source', 'time_zone_confidence', 'time_zone_updated_at',
        // Amelia.
        'usedTokens', 'googleCalendarEventId', 'googleMeetUrl', 'outlookCalendarEventId', 'microsoftTeamsUrl',
        'appleCalendarEventId', 'zoomMeeting', 'lessonSpace', 'actionsCompleted', 'triggeredActions', 'error',
    ];

    /**
     * What a snapshot of one of these types holds, or null when it holds no
     * object.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>|null
     */
    public static function of(string $type, array $data): ?array
    {
        $parts = [];
        if ('redirect' === $type) {
            $row = self::map($data['row'] ?? null);
            foreach ($row as $column => $value) {
                if (! self::own_business($type, '', (string) $column)) {
                    $parts[ 'col:' . $column ] = self::plain($value);
                }
            }
            return [] === $row ? null : $parts;
        }
        $sets = array_values(self::map($data['sets'] ?? null));
        if ([] === self::rows_of($sets[0] ?? null)) {
            return null;
        }
        foreach ($sets as $set) {
            $table = self::table_of($set);
            foreach (self::rows_of($set) as $id => $row) {
                foreach ($row as $column => $value) {
                    if (! self::own_business($type, $table, $column)) {
                        $parts[ "row:$table:$id:$column" ] = self::plain($value);
                    }
                }
            }
        }
        ksort($parts, SORT_STRING);

        return $parts;
    }

    /**
     * Whether what a write left cannot be told from its snapshot, so its undo
     * point stays with the ledger: a kind that saves no rows, or a redirect
     * the write moved to another path.
     *
     * @param array<array-key, mixed> $data
     */
    public static function unknowable(string $type, array $data): bool
    {
        if ('redirect' === $type) {
            $id  = self::map($data['row'] ?? null)['id'] ?? 0;
            $now = is_numeric($id) && (int) $id > 0 ? Redirect_Store::get((int) $id) : null;
            return null !== $now && ($now['source_path'] ?? '') !== ($data['source_path'] ?? '');
        }
        return true !== (bool) ($data['tables_exist'] ?? false) || 'amelia_event_booking' === ($data['kind'] ?? '');
    }

    /**
     * The expected hashes less those of CRM rows that are gone now: a list a
     * person left or a contact someone deleted is never put back
     * (Crm_Rows_Snapshot::restore() names it), so it blocks nothing.
     *
     * @param array<string, string>     $expected
     * @param array<string, mixed>|null $now
     * @return array<string, string>
     */
    public static function less_removed(string $type, array $expected, ?array $now): array
    {
        if (Crm_Rows_Snapshot::TYPE !== $type) {
            return $expected;
        }
        if (null === $now) {
            return [];
        }

        return array_filter($expected, static fn (string $key): bool => $key === $type || array_key_exists($key, $now), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Snapshot data whose rows hold, outside $keys, what they hold now.
     * A row that is gone now stays as saved: the restore decides about it.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, mixed> $now  Data captured now.
     * @param array<int, string>      $keys
     * @return array<array-key, mixed>
     */
    public static function limited(string $type, array $data, array $now, array $keys): array
    {
        if ('redirect' === $type) {
            $data['row'] = self::merged($type, '', 'col:', self::text_keys($data['row'] ?? null), self::text_keys($now['row'] ?? null), $keys);
            return $data;
        }
        $current = [];
        foreach (self::map($now['sets'] ?? null) as $set) {
            foreach (self::rows_of($set) as $id => $row) {
                $current[ self::table_of($set) ][ $id ] = $row;
            }
        }
        $sets = array_values(self::map($data['sets'] ?? null));
        foreach ($sets as $i => $set) {
            $table = self::table_of($set);
            $rows  = [];
            foreach (self::rows_of($set) as $id => $row) {
                $held   = $current[ $table ][ $id ] ?? null;
                $rows[] = null === $held ? $row : self::merged($type, $table, "row:$table:$id:", $row, $held, $keys);
            }
            $set         = self::map($set);
            $set['rows'] = $rows;
            $sets[ $i ]  = $set;
        }
        $data['sets'] = $sets;

        return $data;
    }

    /**
     * One saved row with every column outside $keys as it is now.
     *
     * @param string               $prefix What a column's key starts with.
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $now
     * @param array<int, string>   $keys
     * @return array<string, mixed>
     */
    private static function merged(string $type, string $table, string $prefix, array $saved, array $now, array $keys): array
    {
        $out     = $saved;
        $touched = false;
        foreach ($saved as $column => $value) {
            if (! array_key_exists($column, $now) || self::plain($now[ $column ]) === self::plain($value)) {
                continue;
            }
            if (in_array($column, self::COUNTERS, true)) {
                $out[ $column ] = $now[ $column ];
            } elseif (! self::own_business($type, $table, $column) && ! in_array($prefix . $column, $keys, true)) {
                $out[ $column ] = $now[ $column ];
                $touched        = true;
            }
        }
        foreach ($touched ? self::STAMPS : [] as $column) {
            if (array_key_exists($column, $now) && array_key_exists($column, $saved)) {
                $out[ $column ] = $now[ $column ];
            }
        }

        return $out;
    }

    /** Whether a column is left out of every comparison (see the class comment). */
    private static function own_business(string $type, string $table, string $column): bool
    {
        return in_array($column, self::STAMPS, true)
            || in_array($column, self::COUNTERS, true)
            || (Crm_Rows_Snapshot::TYPE === $type && in_array($column, Crm_Rows_Snapshot::decided_columns($table), true));
    }

    private static function table_of(mixed $set): string
    {
        $table = self::map($set)['table'] ?? '';
        return is_string($table) ? $table : '';
    }

    /** @return array<int, array<string, mixed>> The set's rows by id. */
    private static function rows_of(mixed $set): array
    {
        $out = [];
        foreach (self::map(self::map($set)['rows'] ?? null) as $row) {
            $row = self::text_keys($row);
            $id  = $row['id'] ?? 0;
            if (is_numeric($id) && (int) $id > 0) {
                $out[ (int) $id ] = $row;
            }
        }
        return $out;
    }

    /** A stored value the way every read of it compares: numbers as text. */
    private static function plain(mixed $value): mixed
    {
        return is_scalar($value) ? (string) $value : $value;
    }

    /** @return array<string, mixed> */
    private static function text_keys(mixed $value): array
    {
        $out = [];
        foreach (self::map($value) as $key => $item) {
            $out[ (string) $key ] = $item;
        }
        return $out;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
