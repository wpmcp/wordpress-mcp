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
     * calls.
     *
     * @return list<string>
     * @throws Unclear_Sql When one of them cannot be read, or a list is not given.
     */
    public static function reached_by(string $sql, Sql_Catalog $catalog): array
    {
        $tokens = Database_Guard::lex_tokens($sql, false, true);
        if (null !== $tokens && self::only_describes($tokens)) {
            return [];
        }
        $schemas = array_values(array_diff($catalog->other_schemas(), Database_Guard::SYSTEM_SCHEMAS));
        $open    = [ Sql_Catalog::own() ];
        $queue   = [ $sql ];
        $reached = [];
        $done    = [];
        while ([] !== $queue) {
            $identifiers = self::identifiers(array_pop($queue));
            $named       = array_merge([], ...array_values(Sql_Names::resolve($identifiers, $schemas)));
            $open        = array_values(array_unique(array_merge($open, $named)));
            foreach ($open as $schema) {
                $views  = $catalog->views($schema);
                $bodies = array_intersect_key($views, array_flip(array_merge([], ...array_values(Sql_Names::resolve($identifiers, array_map('strval', array_keys($views)))))));
                foreach ($catalog->routines_named($schema, $identifiers) as $name => $texts) {
                    $bodies[ $name ] = array_merge($bodies[ $name ] ?? [], $texts);
                }
                foreach ($bodies as $name => $texts) {
                    if (isset($done[ $schema ][ $name ])) {
                        continue;
                    }
                    $done[ $schema ][ $name ] = true;
                    if (in_array('', $texts, true)) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by Sql_Reach and sent as text in a tool answer.
                        throw new Unclear_Sql(sprintf('The query did not run: it uses "%s", a database view or function whose definition the site\'s database user may not see, so its contents cannot be checked. No opt-in covers that. Query the tables themselves, or ask the person who runs the database: for a view, give this user the SHOW VIEW privilege; for a function, create it again as this user.', $name));
                    }
                    array_push($queue, ...$texts);
                    array_push($reached, ...$texts);
                }
            }
        }

        return $reached;
    }

    /**
     * Database_Guard::sql_identifiers(), or an Unclear_Sql.
     *
     * @return list<string>
     * @throws Unclear_Sql
     */
    public static function identifiers(string $sql): array
    {
        $identifiers = Database_Guard::sql_identifiers($sql);
        if (null === $identifiers) {
            throw new Unclear_Sql('The query did not run: it, or a view or function it uses, could not be read. Check that every quote and comment is closed.');
        }

        return array_values($identifiers);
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
     * Not when it has a condition, which can call a function.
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
            if ('c' === $type || [ 'p', '(' ] === [ $type, $value ] || ('id' === $type && (str_contains($value, 'select') || in_array($value, [ 'with', 'values', 'where', 'insert', 'replace', 'update', 'delete' ], true) || ('table' === $value && 'show' !== $first[1])))) {
                return false;
            }
        }

        return true;
    }
}
