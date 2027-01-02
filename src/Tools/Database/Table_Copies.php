<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Recognises the tables the database tools keep closed by their columns, so
 * that a copy a migration or backup left behind is treated like the table
 * itself, whatever it is called (wpmcp-pro#1193). A part whose columns have
 * only general names cannot be told from a table of another plugin.
 */
final class Table_Copies
{
    /**
     * Per kind, sets of columns: a table with every column of one set holds
     * that kind of data, whatever else it holds. One column is enough when its
     * name says what it is, so that part of a table is recognised as well.
     * Names other plugins use for data of their own, such as email or
     * user_agent, never stand alone.
     */
    private const SIGNATURES = [
        'options'    => [ [ 'option_name', 'option_value', 'option_id' ], [ 'option_name', 'option_value', 'autoload' ] ],
        'sitemeta'   => [ [ 'meta_id', 'site_id', 'meta_key', 'meta_value' ] ],
        'users'      => [ [ 'user_pass' ], [ 'user_activation_key' ] ],
        'usermeta'   => [ [ 'umeta_id', 'user_id', 'meta_key', 'meta_value' ] ],
        'ledger'     => [ [ 'before_blob' ] ],
        'post'       => [ [ 'meta_id', 'post_id', 'meta_key', 'meta_value' ] ],
        'order'      => [ [ 'id', 'order_id', 'meta_key', 'meta_value' ] ],
        'order_item' => [ [ 'meta_id', 'order_item_id', 'meta_key', 'meta_value' ] ],
        'term'       => [ [ 'meta_id', 'term_id', 'meta_key', 'meta_value' ] ],
        'comment'    => [ [ 'meta_id', 'comment_id', 'meta_key', 'meta_value' ] ],
        'orders'     => [ [ 'billing_email' ], [ 'customer_note' ] ],
        'addresses'  => [ [ 'address_type', 'address_1' ], [ 'order_id', 'address_1' ] ],
        'customers'  => [ [ 'customer_id', 'username', 'email', 'first_name' ], [ 'customer_id', 'username', 'email', 'last_name' ], [ 'customer_id', 'username', 'email', 'postcode' ], [ 'customer_id', 'username', 'email', 'city' ] ],
        'sessions'   => [ [ 'session_value' ] ],
        'downloads'  => [ [ 'user_email', 'download_id' ], [ 'user_email', 'order_key' ], [ 'user_email', 'permission_id' ] ],
        'comments'   => [ [ 'comment_author_email' ], [ 'comment_author_ip' ], [ 'comment_agent' ] ],
        'api_keys'   => [ [ 'consumer_secret' ], [ 'consumer_key' ] ],
        'webhooks'   => [ [ 'secret', 'delivery_url' ], [ 'secret', 'webhook_id' ] ],
        'tokens'     => [ [ 'token', 'gateway_id' ] ],
        'signups'    => [ [ 'activation_key', 'signup_id' ], [ 'activation_key', 'user_login' ] ],
        'log'        => [ [ 'user_ip_address', 'permission_id' ] ],
        'operations' => [ [ 'order_key', 'cart_hash' ] ],
    ];

    /** Columns that say what a table is only when it has no others. */
    private const ONLY = [
        'options'    => [ 'option_name', 'option_value' ],
        'sitemeta'   => [ 'site_id', 'meta_key', 'meta_value' ],
        'usermeta'   => [ 'user_id', 'meta_key', 'meta_value' ],
        'post'       => [ 'post_id', 'meta_key', 'meta_value' ],
        'order'      => [ 'order_id', 'meta_key', 'meta_value' ],
        'order_item' => [ 'order_item_id', 'meta_key', 'meta_value' ],
        'term'       => [ 'term_id', 'meta_key', 'meta_value' ],
        'comment'    => [ 'comment_id', 'meta_key', 'meta_value' ],
    ];

    /**
     * The closed kinds of the tables these names stand for, by the name as
     * given, the live tables included.
     *
     * @param list<string> $identifiers In lower case.
     * @return array<string, list<string>>
     * @throws Unclear_Sql
     */
    public static function named_in(array $identifiers, Sql_Catalog $catalog): array
    {
        $schemas = array_diff($catalog->other_schemas(), Database_Guard::SYSTEM_SCHEMAS);
        $found   = [];
        foreach ([ Sql_Catalog::own(), ...array_merge([], ...array_values(Sql_Names::resolve($identifiers, array_values($schemas)))) ] as $schema) {
            $named = Sql_Names::resolve($identifiers, $catalog->tables($schema));
            $kinds = self::kinds($schema, array_values(array_unique(array_merge([], ...array_values($named)))));
            foreach ($named as $identifier => $tables) {
                foreach ($tables as $table) {
                    // Listed, but without columns: nothing tells what it holds.
                    $more = $kinds[ Sql_Names::lower($table) ] ?? throw Sql_Catalog::not_listed();

                    $found[ $identifier ] = array_values(array_unique(array_merge($found[ $identifier ] ?? [], $more)));
                }
            }
        }

        return array_filter($found);
    }

    /**
     * The closed kinds of a validated table of this site's database.
     *
     * @return list<string>
     * @throws \RuntimeException When the server does not tell its columns.
     */
    public static function kinds_of_table(string $table): array
    {
        return self::kinds_of([ $table ])[ Sql_Names::lower($table) ] ?? [];
    }

    /**
     * kinds_of_table() for several tables at once, by lower case name.
     *
     * @param list<string> $tables
     * @return array<string, list<string>>
     * @throws \RuntimeException When the server does not tell their columns.
     */
    public static function kinds_of(array $tables): array
    {
        try {
            return self::kinds(Sql_Catalog::own(), $tables);
        } catch (Unclear_Sql) {
            throw new \RuntimeException('The columns of the table could not be read, so nothing was done.');
        }
    }

    /**
     * Whether $table, of these kinds, is a copy of a table that holds
     * credentials. The live users and network tables are
     * Database_Guard::is_protected()'s to decide.
     *
     * @param list<string> $kinds
     */
    public static function is_credential_copy(string $table, array $kinds): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return [] !== array_intersect($kinds, [ 'users', 'usermeta', 'sitemeta', 'ledger' ]) && ! in_array(strtolower($table), array_map('strtolower', [ $wpdb->users, $wpdb->usermeta, (string) $wpdb->sitemeta ]), true);
    }

    /**
     * @param list<string> $tables Names as the server lists them.
     * @return array<string, list<string>> By lower case name.
     * @throws Unclear_Sql
     */
    private static function kinds(string $schema, array $tables): array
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
            throw Sql_Catalog::not_listed();
        }
        $columns = [];
        foreach ((array) $rows as $row) {
            if (is_string($row['name'] ?? null) && is_string($row['col'] ?? null)) {
                $columns[ Sql_Names::lower($row['name']) ][] = strtolower($row['col']);
            }
        }

        return array_map([ self::class, 'match' ], $columns);
    }

    /**
     * @param list<string> $columns In lower case.
     * @return list<string>
     */
    private static function match(array $columns): array
    {
        $kinds = [];
        foreach (self::SIGNATURES as $kind => $sets) {
            $only = self::ONLY[ $kind ] ?? null;
            if (null !== $only && [] === array_diff($only, $columns) && [] === array_diff($columns, $only)) {
                $kinds[] = $kind;
                continue;
            }
            foreach ($sets as $set) {
                if ([] === array_diff($set, $columns)) {
                    $kinds[] = $kind;
                    break;
                }
            }
        }

        return $kinds;
    }
}
