<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Recognises the tables the database tools keep closed by their columns, so
 * that a copy a migration or backup left behind is treated like the table
 * itself, whatever it is called (wpmcp-pro#1193).
 */
final class Table_Copies
{
    /**
     * Per kind: columns a table must all have, others of which it must have
     * some, and how many. At least three together, so that a table of another
     * plugin that shares one or two names is not taken for a copy.
     */
    private const SIGNATURES = [
        'options'    => [ [ 'option_name', 'option_value' ], [ 'option_id', 'autoload' ], 1 ],
        'users'      => [ [ 'user_pass' ], [ 'user_login', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' ], 2 ],
        'usermeta'   => [ [ 'umeta_id', 'user_id', 'meta_key', 'meta_value' ], [], 0 ],
        'ledger'     => [ [ 'operation_id', 'args_hash', 'before_blob' ], [], 0 ],
        'post'       => [ [ 'meta_id', 'post_id', 'meta_key', 'meta_value' ], [], 0 ],
        'order'      => [ [ 'id', 'order_id', 'meta_key', 'meta_value' ], [], 0 ],
        'order_item' => [ [ 'meta_id', 'order_item_id', 'meta_key', 'meta_value' ], [], 0 ],
        'term'       => [ [ 'meta_id', 'term_id', 'meta_key', 'meta_value' ], [], 0 ],
        'comment'    => [ [ 'meta_id', 'comment_id', 'meta_key', 'meta_value' ], [], 0 ],
        'orders'     => [ [ 'billing_email' ], [ 'ip_address', 'user_agent', 'customer_note' ], 2 ],
        'addresses'  => [ [ 'address_type', 'address_1' ], [ 'first_name', 'last_name', 'postcode', 'email', 'phone' ], 1 ],
        'customers'  => [ [ 'customer_id', 'username', 'email' ], [ 'first_name', 'last_name', 'postcode', 'city' ], 1 ],
    ];

    /**
     * The closed kinds of table these statements name, by lower case table
     * name, the live tables included. Null when the server does not tell.
     *
     * @return array<string, string>|null
     */
    public static function named_in(string ...$statements): ?array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $identifiers = [];
        foreach ($statements as $sql) {
            $found = Database_Guard::sql_identifiers($sql);
            if (null === $found) {
                return null;
            }
            $identifiers += array_fill_keys($found, true);
        }

        $own = constant('DB_NAME');
        $own = is_string($own) ? $own : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live schema list; a copy may sit in another database.
        $others = array_filter($wpdb->get_col('SHOW DATABASES'), static fn (mixed $name): bool => is_string($name) && $name !== $own && isset($identifiers[ strtolower($name) ]));
        $kinds  = [];
        foreach ([ $own, ...array_diff($others, Database_Guard::SYSTEM_SCHEMAS) ] as $schema) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live table list; a cached one could miss a new copy.
            $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES FROM %i', $schema));
            if ('' !== $wpdb->last_error) {
                return null;
            }
            $found = self::kinds($schema, array_values(array_filter($tables, static fn (mixed $name): bool => is_string($name) && isset($identifiers[ strtolower($name) ]))));
            if (null === $found) {
                return null;
            }
            $kinds += $found;
        }

        return $kinds;
    }

    /**
     * The closed kind of a validated table of this site's database, or null.
     *
     * @throws \RuntimeException When the server does not tell its columns.
     */
    public static function kind_of(string $table): ?string
    {
        return self::kinds_of([ $table ])[ strtolower($table) ] ?? null;
    }

    /**
     * kind_of() for several tables at once, by lower case name.
     *
     * @param list<string> $tables
     * @return array<string, string>
     * @throws \RuntimeException When the server does not tell their columns.
     */
    public static function kinds_of(array $tables): array
    {
        $own   = constant('DB_NAME');
        $kinds = self::kinds(is_string($own) ? $own : '', $tables);
        if (null === $kinds) {
            throw new \RuntimeException('The columns of the table could not be read, so nothing was done.');
        }

        return $kinds;
    }

    /**
     * Whether $table, of this kind, is a copy of a table that holds
     * credentials. The live users tables are Database_Guard::is_protected()'s
     * to decide.
     */
    public static function is_credential_copy(string $table, ?string $kind): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return in_array($kind, [ 'users', 'usermeta', 'ledger' ], true) && ! in_array(strtolower($table), [ strtolower($wpdb->users), strtolower($wpdb->usermeta) ], true);
    }

    /**
     * @param list<string> $tables Names as the server lists them.
     * @return array<string, string>|null
     */
    private static function kinds(string $schema, array $tables): ?array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        if ([] === $tables) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($tables), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $marks is a run of %s; every name is bound.
        $sql = (string) $wpdb->prepare("SELECT TABLE_NAME AS name, COLUMN_NAME AS col FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME IN ({$marks})", $schema, ...$tables);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the live columns; prepared on the line above.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return null;
        }
        $columns = [];
        foreach ((array) $rows as $row) {
            if (is_string($row['name'] ?? null) && is_string($row['col'] ?? null)) {
                $columns[ strtolower($row['name']) ][] = strtolower($row['col']);
            }
        }

        return array_filter(array_map([ self::class, 'match' ], $columns), 'is_string');
    }

    /** @param list<string> $columns In lower case. */
    private static function match(array $columns): ?string
    {
        foreach (self::SIGNATURES as $kind => [ $all, $some, $least ]) {
            if ([] === array_diff($all, $columns) && count(array_intersect($some, $columns)) >= $least) {
                return $kind;
            }
        }

        return null;
    }
}
