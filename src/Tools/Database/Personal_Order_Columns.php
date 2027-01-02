<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

use WPMCP\MCP\Opt_In_Required;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the columns of the WooCommerce order and customer tables that name a
 * person out of the database tools until a site administrator opts in
 * (wpmcp-pro#1194). The switch is the one for hidden fields: on a site
 * without order tables the same data sits in hidden order fields, which that
 * switch already covers.
 *
 * SQL that names such a table may not name one of its personal columns, nor
 * read columns it does not name. Totals, dates, status, customer ids, state
 * and country stay readable.
 */
final class Personal_Order_Columns
{
    private const NAMES = [ 'first_name', 'last_name', 'email', 'postcode', 'city' ];

    /** Table kind, see Table_Copies => its personal columns. */
    private const COLUMNS = [
        'orders'    => [ 'billing_email', 'ip_address', 'user_agent', 'customer_note' ],
        'addresses' => [ ...self::NAMES, 'company', 'address_1', 'address_2', 'phone' ],
        'customers' => [ ...self::NAMES, 'username' ],
    ];

    /** @throws Opt_In_Required When the statement could read a personal column and nobody opted in. */
    public static function assert_query_allowed(Sql_Reach $reach): void
    {
        if (Hidden_Meta_Guard::is_enabled()) {
            return;
        }
        $tables = $reach->tables(...array_keys(self::COLUMNS));
        if (! $reach->is_known || ([] !== $tables && $reach->any(static fn (string $sql): bool => self::reads($sql, $tables)))) {
            self::refuse('The query did not run: it could read customer names, emails, addresses, notes or IP addresses from the WooCommerce order tables.');
        }
    }

    /**
     * The personal columns of a validated table that stay closed now.
     *
     * @return list<string>
     */
    public static function closed_columns(string $table): array
    {
        return Hidden_Meta_Guard::is_enabled() ? [] : (self::COLUMNS[ Table_Copies::kind_of($table) ?? '' ] ?? []);
    }

    /**
     * $rows of $table with the personal columns masked.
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
     * Refuse a raw row write that selects rows by a personal column: the
     * number of rows would confirm a guess.
     *
     * @param array<array-key, mixed> $where
     * @throws Opt_In_Required
     */
    public static function assert_row_write_allowed(string $table, array $where): void
    {
        if ([] !== array_intersect(array_map(static fn (int|string $column): string => strtolower(trim((string) $column)), array_keys($where)), self::closed_columns($table))) {
            self::refuse('Nothing was written: selecting rows by a customer name, email or address could confirm a guess at it. Select them by their id.');
        }
    }

    private static function refuse(string $what): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed words, sent as text in a tool answer.
        throw new Opt_In_Required($what, Hidden_Meta_Guard::FILTER, '', 'AI cannot switch this on, so ask the person you work for. Without it, use get-order for one order, list-orders for several and get-sales-report for totals. query still reads the other columns when you name each one (no *), such as status, total_amount, date_created_gmt, customer_id and country, with COUNT, SUM and GROUP BY.');
    }

    /**
     * Judged under every way the server could split the text.
     *
     * @param array<string, string> $tables
     */
    private static function reads(string $sql, array $tables): bool
    {
        foreach ([ false, true ] as $no_backslash_escapes) {
            foreach ([ true, false ] as $strict_double_dash) {
                $tokens = Database_Guard::lex_tokens($sql, $no_backslash_escapes, $strict_double_dash);
                if (null === $tokens || self::tokens_read($tokens, $tables)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $tokens
     * @param array<string, string>                   $tables
     */
    private static function tokens_read(array $tokens, array $tables): bool
    {
        $words = [];
        foreach ($tokens as [ $type, $value ]) {
            if ('id' === $type || 'c' === $type) {
                $words[] = $value;
            }
        }
        $named = array_intersect_key($tables, array_flip($words));
        if ([] === $named || Stored_Sql::only_describes($tokens)) {
            return false;
        }
        // A stored function can hand on what it reads in ways not judged here.
        $personal = array_merge([], ...array_values(array_intersect_key(self::COLUMNS, array_flip($named))));
        if (in_array('return', $words, true) || [] !== array_intersect($words, $personal)) {
            return true;
        }
        $code = Database_Guard::without_comments($tokens);
        // "<table> FOR SYSTEM_TIME ALL o" puts a word between the table and its alias.
        $safe = static fn (string $name): bool => 'all' !== $name && ! isset($tables[ $name ]);
        foreach ($code as $i => [ $type, $value ]) {
            // The server may match column names without regard to accents.
            if (('id' === $type && 1 === preg_match('/[\x80-\xFF]/', $value)) || Database_Guard::reads_unnamed_columns($code, $i)) {
                return true;
            }
            if (Database_Guard::is_wildcard($code, $i) && (isset($tables[ $code[ $i - 2 ][1] ?? '' ]) || ! Sql_Wildcards::only_from($code, $i, $safe))) {
                return true;
            }
        }

        return false;
    }
}
