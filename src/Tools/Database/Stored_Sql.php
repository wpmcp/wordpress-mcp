<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Finds the SQL a statement runs through database views and stored functions,
 * so that the guards of the query tool judge that as well: hidden meta
 * (wpmcp-pro#1176), option values (wpmcp-pro#1184), the users tables, the
 * snapshot ledger and the network scope (wpmcp-pro#1192).
 */
final class Stored_Sql
{
    /**
     * The definitions of the views and stored functions $sql names, and of
     * those they name in turn, however deep, with the procedures a function
     * calls. Null when one of them cannot be checked, because the site's
     * database user may not see its text or the text cannot be read.
     *
     * @return list<string>|null
     */
    public static function reached_by(string $sql): ?array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $tokens = Database_Guard::lex_tokens($sql, false, true);
        if (null !== $tokens && self::only_describes($tokens)) {
            return [];
        }
        $own    = constant('DB_NAME');
        $own    = is_string($own) ? $own : '';
        $bodies = self::definitions($own);
        if (null === $bodies) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live schema list; a view may sit in, or read from, another database.
        $schemas = array_diff(array_filter($wpdb->get_col('SHOW DATABASES'), 'is_string'), [ $own ], Database_Guard::SYSTEM_SCHEMAS);
        $queue   = [ $sql ];
        $reached = [];
        while ([] !== $queue) {
            $identifiers = Database_Guard::sql_identifiers(array_pop($queue));
            if (null === $identifiers) {
                return null;
            }
            foreach ($schemas as $at => $schema) {
                if (in_array(strtolower($schema), $identifiers, true)) {
                    $more = self::definitions($schema);
                    if (null === $more) {
                        return null;
                    }
                    foreach ($more as $name => $texts) {
                        $bodies[ $name ] = array_merge($bodies[ $name ] ?? [], $texts);
                    }
                    unset($schemas[ $at ]);
                }
            }
            foreach (array_intersect_key($bodies, array_flip(array_map(static fn (string $name): string => 'n:' . $name, $identifiers))) as $name => $texts) {
                if (in_array('', $texts, true)) {
                    return null;
                }
                array_push($queue, ...$texts);
                array_push($reached, ...$texts);
                unset($bodies[ $name ]);
            }
        }

        return $reached;
    }

    /** Whether a validated table name of this site's database is a view, or the server does not say. */
    public static function is_view(string $table): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live schema, asked right before a write.
        $type = $wpdb->get_var($wpdb->prepare('SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', constant('DB_NAME'), $table));

        return 'VIEW' === $type || '' !== $wpdb->last_error;
    }

    /**
     * SHOW, or DESCRIBE/EXPLAIN of a table: answers with the structure only.
     *
     * @param array<int, array{0: string, 1: string}> $tokens
     */
    public static function only_describes(array $tokens): bool
    {
        $first = $tokens[0] ?? [ 'p', '' ];
        if ('id' !== $first[0] || ! in_array($first[1], [ 'show', 'describe', 'desc', 'explain' ], true)) {
            return false;
        }
        foreach ($tokens as [ $type, $value ]) {
            if ('c' === $type || ('id' === $type && (str_contains($value, 'select') || in_array($value, [ 'with', 'values' ], true) || ('table' === $value && 'show' !== $first[1])))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The views and routines of one database: 'n:' and the lower case name
     * (so that no name becomes a numeric key) => definitions
     * ('' for one the database user may not see). Null when the server does
     * not list them.
     *
     * @return array<string, list<string>>|null
     */
    private static function definitions(string $schema): ?array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $bodies = [];
        $lists  = [
            $wpdb->prepare('SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = %s', $schema),
            $wpdb->prepare('SELECT ROUTINE_NAME AS name, ROUTINE_DEFINITION AS body FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = %s', $schema),
        ];
        foreach ($lists as $list) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; a cached list could miss a new view.
            $rows = $wpdb->get_results($list, ARRAY_A);
            if ('' !== $wpdb->last_error) {
                return null;
            }
            foreach ((array) $rows as $row) {
                if (is_string($row['name'] ?? null)) {
                    $bodies[ 'n:' . strtolower($row['name']) ][] = is_string($row['body'] ?? null) ? $row['body'] : '';
                }
            }
        }

        return $bodies;
    }
}
