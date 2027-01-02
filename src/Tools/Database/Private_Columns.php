<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

use WPMCP\MCP\Opt_In_Required;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps two sorts of plain columns out of the database tools.
 *
 * Keys, such as the secret of a WooCommerce API key, are never shown, like
 * other credentials. Columns that name a person, in the WooCommerce order,
 * customer, session and download tables and in comments, stay closed until a
 * site administrator opts in (wpmcp-pro#1194). That switch is the one for
 * hidden fields: on a site without order tables the same data sits in hidden
 * order fields, which it already covers.
 *
 * SQL that names such a table may not name one of these columns, nor read
 * columns it does not name. Totals, dates, status, customer ids, state and
 * country stay readable.
 */
final class Private_Columns
{
    private const NAMES = [ 'first_name', 'last_name', 'email', 'postcode', 'city' ];

    /** Table kind, see Table_Copies => columns no opt-in opens. */
    private const KEYS = [
        'api_keys' => [ 'consumer_key', 'consumer_secret', 'nonces' ],
        'webhooks' => [ 'secret' ],
        'tokens'   => [ 'token' ],
        'signups'  => [ 'activation_key' ],
    ];

    /** Table kind => its personal columns. */
    private const PERSONAL = [
        'signups'    => [ 'user_email' ],
        'log'        => [ 'user_ip_address' ],
        'operations' => [ 'order_key' ],
        'orders'     => [ 'billing_email', 'ip_address', 'user_agent', 'customer_note' ],
        'addresses'  => [ ...self::NAMES, 'company', 'address_1', 'address_2', 'phone' ],
        'customers'  => [ ...self::NAMES, 'username' ],
        'sessions'   => [ 'session_key', 'session_value' ],
        'downloads'  => [ 'user_email', 'order_key' ],
        'comments'   => [ 'comment_author_email', 'comment_author_ip', 'comment_agent' ],
    ];

    /**
     * @throws Opt_In_Required   When the statement could read a personal column and nobody opted in.
     * @throws \RuntimeException When it could read a key.
     */
    public static function assert_query_allowed(Sql_Reach $reach): void
    {
        if (null !== $reach->problem) {
            self::refuse_key($reach->problem);
        }
        if (self::reaches($reach, self::KEYS)) {
            self::refuse_key('The query did not run: it could read a key or secret: of the WooCommerce REST API, a webhook, a saved payment method or a pending signup. They are never shown, and no opt-in changes that. Name the other columns one by one (no *), such as the id, name, description, status or type.');
        }
        if (! Hidden_Meta_Guard::is_enabled() && self::reaches($reach, self::PERSONAL)) {
            self::refuse_personal('The query did not run: it could read personal data of customers or comment authors, such as names, emails, addresses or IP addresses.', array_values($reach->tables(...array_keys(self::PERSONAL))));
        }
    }

    /**
     * The columns of a validated table that stay closed now.
     *
     * @return list<string>
     */
    public static function closed_columns(string $table): array
    {
        return [ ...self::keys_of($table), ...self::personal_columns($table) ];
    }

    /**
     * The keys among them, which stay closed with the opt-in as well.
     *
     * @return list<string>
     */
    public static function keys_of(string $table): array
    {
        return self::columns(self::KEYS, Table_Copies::kinds_of_table($table));
    }

    /** @return list<string> */
    private static function personal_columns(string $table): array
    {
        return Hidden_Meta_Guard::is_enabled() ? [] : self::columns(self::PERSONAL, Table_Copies::kinds_of_table($table));
    }

    /**
     * @param array<string, list<string>> $map
     * @param list<string>                $kinds
     * @return list<string>
     */
    private static function columns(array $map, array $kinds): array
    {
        return array_values(array_unique(array_merge([], ...array_values(array_intersect_key($map, array_flip($kinds))))));
    }

    /**
     * $rows of $table with the closed columns masked.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    public static function mask_rows(string $table, array $rows): array
    {
        $closed = self::closed_columns($table);

        foreach ([] === $closed ? [] : $rows as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach ($row as $column => $value) {
                if (null !== $value && '' !== $value && in_array(strtolower((string) $column), $closed, true)) {
                    $row[ $column ] = Hidden_Meta_Guard::MASK;
                }
            }
            $rows[ $index ] = $row;
        }

        return $rows;
    }

    /**
     * Refuse a raw row write that selects rows by a closed column: the
     * number of rows would confirm a guess.
     *
     * @param array<array-key, mixed> $where
     * @throws Opt_In_Required
     * @throws \RuntimeException
     */
    public static function assert_row_write_allowed(string $table, array $where): void
    {
        $columns = array_map(static fn (int|string $column): string => Sql_Names::lower(trim((string) $column)), array_keys($where));
        $names   = static fn (array $closed): bool => [] !== array_filter($columns, static fn (string $column): bool => [] !== array_filter($closed, static fn (string $one): bool => Sql_Names::alike($column, $one)));
        if ($names(self::keys_of($table))) {
            self::refuse_key('Nothing was written: selecting rows by a key could confirm a guess at it. Select them by their id.');
        }
        if ($names(self::personal_columns($table))) {
            self::refuse_personal('Nothing was written: selecting rows by a name, email or address could confirm a guess at it. Select them by their id.', Table_Copies::kinds_of_table($table));
        }
    }

    private static function refuse_key(string $why): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed words and a name from the query, sent as text in a tool answer.
        throw new \RuntimeException($why);
    }

    /** @param list<string> $kinds */
    private static function refuse_personal(string $what, array $kinds): never
    {
        $instead = [] === array_diff(array_intersect($kinds, array_keys(self::PERSONAL)), [ 'comments' ])
            ? 'use get-comment for one comment or list-comments for several. query still reads the other columns when you name each one (no *), such as comment_ID, comment_post_ID, comment_approved and comment_date.'
            : 'use get-order for one order, list-orders for several and get-sales-report for totals. query still reads the other columns when you name each one (no *), such as status, total_amount, date_created_gmt, customer_id and country, with COUNT, SUM and GROUP BY.';
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed words, sent as text in a tool answer.
        throw new Opt_In_Required($what, Hidden_Meta_Guard::FILTER, '', 'AI cannot switch this on, so ask the person you work for. Without it, ' . $instead);
    }

    /** @param array<string, list<string>> $map Table kind => closed columns. */
    private static function reaches(Sql_Reach $reach, array $map): bool
    {
        $closed = array_map(static fn (array $kinds): array => self::columns($map, $kinds), $reach->table_kinds(...array_keys($map)));

        return [] !== $closed && $reach->any(static fn (string $sql): bool => self::reads($sql, $closed));
    }

    /**
     * Judged under every way the server could split the text.
     *
     * @param array<string, list<string>> $closed Table name => closed columns.
     */
    private static function reads(string $sql, array $closed): bool
    {
        foreach ([ false, true ] as $no_backslash_escapes) {
            foreach ([ true, false ] as $strict_double_dash) {
                $tokens = Database_Guard::lex_tokens($sql, $no_backslash_escapes, $strict_double_dash);
                if (null === $tokens || self::tokens_read($tokens, $closed)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $tokens
     * @param array<string, list<string>>             $closed
     */
    private static function tokens_read(array $tokens, array $closed): bool
    {
        $words = [];
        foreach ($tokens as [ $type, $value ]) {
            if ('id' === $type || 'c' === $type) {
                $words[] = $value;
            }
        }
        $named = array_intersect_key($closed, array_flip($words));
        if ([] === $named || Stored_Sql::only_describes($tokens)) {
            return false;
        }
        // A stored function can hand on what it reads in ways not judged here.
        if (in_array('return', $words, true) || [] !== array_intersect($words, array_merge([], ...array_values($named)))) {
            return true;
        }
        $code = Database_Guard::without_comments($tokens);
        // "<table> FOR SYSTEM_TIME ALL o" puts a word between the table and its alias.
        $safe = static fn (string $name): bool => 'all' !== $name && ! isset($closed[ $name ]);
        foreach ($code as $i => [ $type, $value ]) {
            // The server may match column names without regard to accents.
            if (('id' === $type && 1 === preg_match('/[\x80-\xFF]/', $value)) || Database_Guard::reads_unnamed_columns($code, $i)) {
                return true;
            }
            if (Database_Guard::is_wildcard($code, $i) && (isset($closed[ $code[ $i - 2 ][1] ?? '' ]) || ! Sql_Wildcards::only_from($code, $i, $safe))) {
                return true;
            }
        }

        return false;
    }
}
