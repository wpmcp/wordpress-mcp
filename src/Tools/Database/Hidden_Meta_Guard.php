<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Tools\Content\Code_Posts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the values of hidden meta (names with a leading underscore) of posts,
 * orders, order items, terms and comments out of the database tools until a
 * site administrator opts in (wpmcp-pro#1176, #1185).
 *
 * SQL that can read meta_value of such a table (Hidden_Meta_Tables) runs only
 * when it is a plain lookup, one SELECT in which every meta table is limited by
 * meta_key = '<name>' or meta_key IN ('<name>', ...), and none of the names
 * is hidden. Everything the parser here does not know is refused. Fields a
 * person opened under Hidden fields stay with get-post-meta, which masks the
 * credentials inside them; a SQL function would get around that mask.
 */
final class Hidden_Meta_Guard
{
    public const FILTER = 'wpmcp_enable_query_hidden_meta';

    /** What a tool shows in place of a hidden value. */
    public const MASK = '[HIDDEN FIELD]';

    private const MAX_NAMES = 50;

    /** Server tables that keep samples of column values, for the optimizer. */
    private const VALUE_SAMPLES = [ 'column_statistics', 'column_stats' ];

    /** Words that end a table reference or a condition. */
    private const CLAUSES = [ 'where', 'on', 'join', 'inner', 'left', 'cross', 'group', 'order', 'having', 'limit' ];

    /** Words that make a statement more than one SELECT over joined tables. */
    private const NOT_PLAIN = [ 'union', 'intersect', 'except', 'minus', 'table', 'with', 'into', 'natural', 'using', 'values', 'procedure', 'lateral', 'right', 'json_table' ];

    /** Words that may stand before a parenthesis in a condition without calling a function. */
    private const OPERATORS = [ 'and', 'or', 'not', 'in', 'like', 'between', 'is', 'null' ];

    /** Functions a condition may call, on anything but the value. */
    private const FUNCTIONS = [ 'now', 'curdate', 'current_date', 'current_timestamp', 'date', 'date_sub', 'date_add', 'year', 'month', 'lower', 'upper', 'cast' ];

    /**
     * Condition words refused everywhere: CASE hides an AND that does not
     * limit the rows, the others can fail or stall on a hidden row that the
     * server happens to test first, which would tell something about it.
     */
    private const UNSAFE_CONDITION_WORDS = [ 'case', 'xor', 'regexp', 'rlike', 'div', 'mod', 'json', 'member', 'sounds' ];

    /** All a condition on the value may hold besides table names and numbers. */
    private const VALUE_CONDITION_WORDS = [ 'meta_value', 'meta_key', 'id', 'post_id', 'post_parent', 'order_id', 'order_item_id', 'term_id', 'comment_id', 'and', 'or', 'not', 'in', 'like', 'between', 'is', 'null', 'cast', 'as', 'decimal', 'signed', 'unsigned', 'char' ];

    public static function is_enabled(): bool
    {
        /**
         * Filters whether the database tools may read hidden meta values of posts, orders, terms and comments.
         *
         * @param bool $allow Default false.
         */
        return true === apply_filters('wpmcp_enable_query_hidden_meta', false);
    }

    /** @throws Opt_In_Required When $sql could read a hidden value and nobody opted in. */
    public static function assert_query_allowed(string $sql, ?Sql_Reach $reach = null): void
    {
        if (self::is_enabled()) {
            return;
        }
        $reach ??= Sql_Reach::of($sql);
        $copies  = $reach->tables(...Hidden_Meta_Tables::kinds());
        $reads   = static fn (string $text): bool => self::stored_sql_reads_values($text, $copies);
        if (! $reach->is_known || [] !== array_filter($reach->stored, $reads)) {
            $kinds = self::kinds_in($copies, $sql, ...$reach->stored);
            self::refuse('The query did not run: it uses a database view or function that can read hidden %s fields (names that start with an underscore), or whose definition cannot be checked.', $kinds);
        }
        if (! self::reads_values($sql, $copies)) {
            return;
        }
        $names = self::looked_up_names($sql);
        if (null === $names || [] !== array_filter(array_keys($copies), static fn (string $name): bool => ! Hidden_Meta_Tables::is_site_table($name))) {
            $kinds = self::kinds_in($copies, $sql);
            self::refuse('The query did not run: it could read or reveal the values of hidden %s fields (names that start with an underscore).', $kinds);
        }
        foreach ($names as $table => $keys) {
            if (self::any_hidden($table, $keys)) {
                $kinds = self::kinds_in([], $table);
                self::refuse('The query did not run: it reads the value of a hidden %s field (a name that starts with an underscore, or a field that holds code).', $kinds);
            }
        }
    }

    /**
     * @param string       $what  What did not happen and why, with %s for the kinds of meta.
     * @param list<string> $kinds The kinds of meta it is about, see Hidden_Meta_Tables.
     * @throws Opt_In_Required Always.
     */
    private static function refuse(string $what, array $kinds): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed words and this site's table names, sent as text in a tool answer, where entities would garble the SQL example.
        throw new Opt_In_Required(sprintf($what, Hidden_Meta_Tables::label($kinds)), self::FILTER, '', 'AI cannot switch this on, so ask the person you work for. Without it: ' . Hidden_Meta_Tables::advice($kinds));
    }

    /**
     * The kinds of meta table these statements name.
     *
     * @param array<string, string> $copies Lower case table name => kind, for tables known by their columns.
     * @return list<string>
     */
    private static function kinds_in(array $copies, string ...$statements): array
    {
        $names = array_merge(...array_map(static fn (string $sql): array => Database_Guard::sql_identifiers($sql) ?? [ $sql ], array_values($statements)));

        return array_values(array_unique(array_filter(array_map(static fn (string $name): ?string => $copies[ $name ] ?? Hidden_Meta_Tables::kind_of($name), $names), 'is_string')));
    }

    // ------------------------------------------------------------------
    // Can this SQL read a value?
    // ------------------------------------------------------------------

    /**
     * Judged under every way the server could split the text, like the option guard.
     *
     * @param array<string, string> $copies
     */
    private static function reads_values(string $sql, array $copies): bool
    {
        foreach ([ false, true ] as $no_backslash_escapes) {
            foreach ([ true, false ] as $strict_double_dash) {
                $tokens = Database_Guard::lex_tokens($sql, $no_backslash_escapes, $strict_double_dash);
                if (null === $tokens ? [] !== $copies || Hidden_Meta_Tables::is_meta_table($sql) : self::tokens_read_values($tokens, $copies)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<int, array{0: string, 1: string}> $tokens
     * @param array<string, string>                   $copies
     */
    private static function tokens_read_values(array $tokens, array $copies): bool
    {
        $words = [];
        foreach ($tokens as [ $type, $value ]) {
            if ('id' === $type || 'c' === $type) {
                $words[] = $value;
            }
        }
        $code = Database_Guard::without_comments($tokens);
        // Warnings quote the text of a value that is not a number, also of
        // rows the query before it left out.
        $warnings = [ 'id', 'show' ] === ($code[0] ?? null) ? [ 'warnings', 'errors' ] : [ 'warning_count', 'error_count' ];
        if ([] !== array_intersect($words, $warnings) || [] !== array_intersect($words, self::VALUE_SAMPLES)) {
            return true;
        }
        if ([] === array_filter($words, static fn (string $word): bool => isset($copies[ $word ]) || Hidden_Meta_Tables::is_meta_table($word)) || Stored_Sql::only_describes($tokens)) {
            return false;
        }
        if (in_array('meta_value', $words, true)) {
            return true;
        }
        foreach ($code as $i => [ $type, $value ]) {
            // The server may match column names without regard to accents.
            if ('id' === $type && 1 === preg_match('/[\x80-\xFF]/', $value)) {
                return true;
            }
            if (Database_Guard::reads_unnamed_columns($code, $i) || (Database_Guard::is_wildcard($code, $i) && ! Sql_Wildcards::only_from($code, $i, [ Hidden_Meta_Tables::class, 'is_parent_table' ]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a view or routine definition can read values. A function that names the table at all counts.
     *
     * @param array<string, string> $copies
     */
    private static function stored_sql_reads_values(string $text, array $copies): bool
    {
        return self::reads_values($text, $copies) || (false !== stripos($text, 'return') && Hidden_Meta_Tables::is_meta_table($text));
    }

    // ------------------------------------------------------------------
    // The plain lookup
    // ------------------------------------------------------------------

    /**
     * The meta_key names a plain lookup is limited to, by meta table, or
     * null when $sql is not a plain lookup.
     *
     * @return array<string, list<string>>|null
     */
    private static function looked_up_names(string $sql): ?array
    {
        $tokens = self::unambiguous_tokens($sql);
        if (null === $tokens || [ 'id', 'select' ] !== ($tokens[0] ?? null)) {
            return null;
        }
        $words = array_column(array_filter($tokens, static fn (array $token): bool => 'id' === $token[0]), 1);
        $count = array_count_values($words);
        if (1 !== $count['select'] || 1 !== ($count['from'] ?? 0) || [] !== array_intersect($words, self::NOT_PLAIN)) {
            return null;
        }
        foreach ($tokens as [ $type, $value ]) {
            if (('p' === $type && in_array($value, [ '@', ':', '{', '}', ';' ], true)) || ('id' === $type && 1 === preg_match('/[\x80-\xFF]/', $value))) {
                return null;
            }
        }

        $from = self::parse_from($tokens, (int) array_search([ 'id', 'from' ], $tokens, true) + 1);
        if (null === $from) {
            return null;
        }
        $metas = array_filter($from['tables'], [ Hidden_Meta_Tables::class, 'is_meta_table' ]);
        $names = [];
        foreach ($metas as $alias => $table) {
            $keys = null;
            foreach (array_merge($from['always'], $from['own'][ $alias ]) as $condition) {
                $keys ??= self::named_keys($condition, $alias, 1 === count($metas));
            }
            if (null === $keys || ! Hidden_Meta_Tables::is_site_table($table)) {
                return null;
            }
            $names[ $table ] = array_merge($names[ $table ] ?? [], $keys);
        }

        return [] === $names ? null : $names;
    }

    /**
     * The tokens of $sql when every server mode reads it the same way: no
     * comment, backslash or double quote, and only plain backticked names
     * that are not words this parser gives a meaning.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function unambiguous_tokens(string $sql): ?array
    {
        if (1 === preg_match('/["\\\\]/', $sql)) {
            return null;
        }
        $tokens = Database_Guard::lex_tokens($sql, false, true);
        if (null === $tokens || $tokens !== Database_Guard::lex_tokens($sql, false, false) || $tokens !== Database_Guard::without_comments($tokens)) {
            return null;
        }
        $reserved = array_merge([ 'select', 'from', 'as' ], self::CLAUSES, self::NOT_PLAIN, self::OPERATORS, self::UNSAFE_CONDITION_WORDS);
        preg_match_all('/`([^`]*)`?/', $sql, $quoted);
        foreach ($quoted[1] as $name) {
            if (1 !== preg_match('/^[A-Za-z0-9_$]+$/D', $name) || in_array(strtolower($name), $reserved, true)) {
                return null;
            }
        }
        if ([ 'p', ';' ] === end($tokens)) {
            array_pop($tokens);
        }

        return $tokens;
    }

    /**
     * The joined tables by alias, the conditions every result row meets, and
     * the ON conditions that limit one table's own rows. An ON of a LEFT JOIN
     * limits only the table it joins.
     *
     * @param list<array{0: string, 1: string}> $tokens
     * @return array{tables: array<string, string>, always: list<list<array{0: string, 1: string}>>, own: array<string, list<list<array{0: string, 1: string}>>>}|null
     */
    private static function parse_from(array $tokens, int $i): ?array
    {
        $out  = [ 'tables' => [], 'always' => [], 'own' => [] ];
        $left = false;
        do {
            [ $type, $table ] = $tokens[ $i ] ?? [ 'p', '' ];
            if ('id' !== $type || in_array($table, self::CLAUSES, true)) {
                return null;
            }
            ++$i;
            $alias = $table;
            $as    = 'as' === self::word($tokens, $i);
            $next  = self::word($tokens, $as ? $i + 1 : $i);
            if ('' !== $next && ! in_array($next, self::CLAUSES, true)) {
                $alias = $next;
                $i    += $as ? 2 : 1;
            } elseif ($as) {
                return null;
            }
            if (isset($out['tables'][ $alias ]) || ctype_digit($alias)) {
                return null;
            }
            $out['tables'][ $alias ] = $table;
            $out['own'][ $alias ]    = [];

            if ('on' === self::word($tokens, $i)) {
                $conditions = self::conditions($tokens, $i);
                if (null === $conditions) {
                    return null;
                }
                $out['own'][ $alias ] = $conditions;
                if (! $left) {
                    array_push($out['always'], ...$conditions);
                }
            } elseif ($left) {
                return null;
            }

            $more = [ 'p', ',' ] === ($tokens[ $i ] ?? null);
            $left = 'left' === self::word($tokens, $i);
            if ($more) {
                ++$i;
                continue;
            }
            if ($left || in_array(self::word($tokens, $i), [ 'inner', 'cross' ], true)) {
                ++$i;
                $i += $left && 'outer' === self::word($tokens, $i) ? 1 : 0;
                if ('join' !== self::word($tokens, $i)) {
                    return null;
                }
            }
            $more = 'join' === self::word($tokens, $i);
            $i   += $more ? 1 : 0;
        } while ($more);

        if ('where' === self::word($tokens, $i)) {
            $conditions = self::conditions($tokens, $i);
            if (null === $conditions) {
                return null;
            }
            array_push($out['always'], ...$conditions);
        }
        // Grouping, sorting and limits work on the rows that are left.
        if (isset($tokens[ $i ]) && ! in_array(self::word($tokens, $i), [ 'group', 'order', 'having', 'limit' ], true)) {
            return null;
        }
        $aliases = array_keys($out['tables']);
        foreach (array_merge($out['always'], ...array_values($out['own'])) as $condition) {
            if (! self::is_safe_condition($condition, $aliases)) {
                return null;
            }
        }

        return $out;
    }

    /** @param list<array{0: string, 1: string}> $tokens */
    private static function word(array $tokens, int $i): string
    {
        return 'id' === ($tokens[ $i ][0] ?? '') ? $tokens[ $i ][1] : '';
    }

    /**
     * The conditions after the ON or WHERE at $i that all have to hold: split
     * at each AND outside parentheses that is not the AND of a BETWEEN. Null
     * with an OR between them. Leaves $i on the token after the last one.
     *
     * @param list<array{0: string, 1: string}> $tokens
     * @return list<list<array{0: string, 1: string}>>|null
     */
    private static function conditions(array $tokens, int &$i): ?array
    {
        $all     = [];
        $current = [];
        $depth   = 0;
        $between = 0;
        for (++$i; isset($tokens[ $i ]); ++$i) {
            $token  = $tokens[ $i ];
            $depth += [ 'p', '(' ] === $token ? 1 : ([ 'p', ')' ] === $token ? -1 : 0);
            if ($depth < 0) {
                return null;
            }
            if (0 === $depth) {
                $word = self::word($tokens, $i);
                if ([ 'p', ',' ] === $token || in_array($word, self::CLAUSES, true)) {
                    break;
                }
                if ('or' === $word) {
                    return null;
                }
                if ('and' === $word && 0 === $between) {
                    $all[]   = $current;
                    $current = [];
                    continue;
                }
                $between += 'between' === $word ? 1 : ('and' === $word ? -1 : 0);
            }
            $current[] = $token;
        }
        $all[] = $current;

        return 0 === $depth && 0 === $between && ! in_array([], $all, true) ? $all : null;
    }

    /**
     * Whether testing a condition on a row the lookup leaves out tells
     * nothing: no function that waits or fails, no arithmetic that
     * overflows, and around the value itself only simple comparisons.
     *
     * @param list<array{0: string, 1: string}> $condition
     * @param list<int|string>                  $aliases
     */
    private static function is_safe_condition(array $condition, array $aliases): bool
    {
        $on_value = in_array([ 'id', 'meta_value' ], $condition, true);
        foreach ($condition as $i => [ $type, $value ]) {
            $next = $condition[ $i + 1 ] ?? [ 'p', '' ];
            if ('p' === $type) {
                $negative = '-' === $value && $i > 0 && 'p' === $condition[ $i - 1 ][0] && 1 === preg_match('/^\d+$/D', $next[1]);
                if (! $negative && ! in_array($value, [ '(', ')', ',', '.', '=', '<', '>', '!' ], true)) {
                    return false;
                }
                continue;
            }
            if ('s' === $type) {
                continue;
            }
            if (in_array($value, self::UNSAFE_CONDITION_WORDS, true)) {
                return false;
            }
            if ([ 'p', '(' ] === $next && ! in_array($value, array_merge(self::OPERATORS, self::FUNCTIONS, $on_value ? [ 'decimal', 'char' ] : []), true)) {
                return false;
            }
            if ($on_value && 1 !== preg_match('/^\d+$/D', $value) && ! in_array($value, self::VALUE_CONDITION_WORDS, true) && ! in_array($value, $aliases, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of [alias.]meta_key = 'name' or [alias.]meta_key IN ('name',
     * ...), when $condition is exactly that.
     *
     * @param list<array{0: string, 1: string}> $condition
     * @return list<string>|null
     */
    private static function named_keys(array $condition, string $alias, bool $only_meta_table): ?array
    {
        if ([ [ 'id', $alias ], [ 'p', '.' ] ] === array_slice($condition, 0, 2)) {
            $condition = array_slice($condition, 2);
        } elseif (! $only_meta_table) {
            return null;
        }
        if ([ 'id', 'meta_key' ] !== $condition[0]) {
            return null;
        }
        $names = [];
        foreach ($condition as [ $type, $value ]) {
            if ('s' === $type) {
                $names[] = $value;
            }
        }
        $shape = implode(' ', array_map(static fn (array $token): string => 's' === $token[0] ? '?' : $token[1], $condition));

        return 1 === preg_match('/^meta_key (= \?|in \( \?( , \?)* \))$/D', $shape) && count($names) <= self::MAX_NAMES ? $names : null;
    }

    // ------------------------------------------------------------------
    // Which fields are hidden
    // ------------------------------------------------------------------

    /**
     * Whether a name, or a stored name the database takes for the same one
     * (it ignores case, accents and trailing spaces), is hidden.
     *
     * @param list<string> $names
     */
    private static function any_hidden(string $table, array $names): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $kind   = Hidden_Meta_Tables::kind_of($table) ?? 'post';
        $hidden = static fn (mixed $name): bool => is_string($name) && self::is_hidden($name, $kind);
        if ([] !== array_filter($names, $hidden)) {
            return true;
        }
        $marks = implode(', ', array_fill(0, count($names), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $marks is a run of %s; the table and every name are bound.
        $sql = (string) $wpdb->prepare("SELECT DISTINCT BINARY meta_key FROM %i WHERE meta_key IN ({$marks})", $table, ...$names);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the live names decide; prepared on the line above.
        $stored = $wpdb->get_col($sql);

        return '' !== $wpdb->last_error || [] !== array_filter($stored, $hidden);
    }

    /** Whether the value of this meta key is kept from AI until a person opts in. $kind as in Hidden_Meta_Tables. */
    public static function is_hidden(string $key, string $kind = 'post'): bool
    {
        $folded = strtolower(trim($key));
        foreach (Hidden_Meta_Tables::types($kind) as $type) {
            if (str_starts_with($folded, '_') || is_protected_meta($key, $type) || is_protected_meta($folded, $type)) {
                return true;
            }
        }

        return in_array($folded, array_map('strtolower', array_merge([], ...array_values(Code_Posts::code_meta_keys()))), true);
    }

    // ------------------------------------------------------------------
    // Rows other database tools show
    // ------------------------------------------------------------------

    /** The kind of meta a validated table holds, known by its name or its columns, or null. */
    private static function kind_of(string $table): ?string
    {
        $kind = Hidden_Meta_Tables::kind_of($table) ?? Table_Copies::kind_of($table);

        return in_array($kind, Hidden_Meta_Tables::kinds(), true) ? $kind : null;
    }

    /**
     * Whether the value of $row of $table must not be shown.
     *
     * @param array<array-key, mixed> $row
     */
    public static function hides_row(string $table, array $row): bool
    {
        return is_string($row['meta_key'] ?? null) && ! self::is_enabled() && self::hides_key(self::kind_of($table), $row['meta_key']);
    }

    private static function hides_key(?string $kind, mixed $key): bool
    {
        return null !== $kind && is_string($key) && self::is_hidden($key, $kind);
    }

    /**
     * The stored names of $table whose values are hidden now.
     *
     * @return list<string>
     */
    public static function hidden_names(string $table): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $kind = self::kind_of($table);
        if (null === $kind || self::is_enabled()) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live names decide what is hidden.
        $names = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT BINARY meta_key FROM %i WHERE meta_key IS NOT NULL', $table));

        return array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && self::is_hidden($name, $kind)));
    }

    /**
     * $rows of $table with the hidden values masked.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    public static function mask_rows(string $table, array $rows): array
    {
        $kind = self::is_enabled() ? null : self::kind_of($table);
        foreach ($rows as $index => $row) {
            if (is_array($row) && array_key_exists('meta_value', $row) && self::hides_key($kind, $row['meta_key'] ?? null)) {
                $row['meta_value'] = self::MASK; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- masks a fetched row, not a meta query.
                $rows[ $index ]    = $row;
            }
        }

        return $rows;
    }

    /**
     * Refuse a raw row write that would tell a hidden value: one that selects
     * rows by meta_value (the affected count confirms a guess), or one that
     * gives a hidden field another name. A name that is hidden here as well
     * can still be one another tool shows, such as an image's alt text.
     *
     * @param array<array-key, mixed> $where
     * @param array<array-key, mixed> $data
     * @param array<int, mixed>       $rows The matched rows, up to the before-image cap.
     * @throws Opt_In_Required
     */
    public static function assert_row_write_allowed(string $table, array $where, array $data, array $rows): void
    {
        $kind = self::kind_of($table);
        if (null === $kind || self::is_enabled()) {
            return;
        }
        $where = array_change_key_case($where);
        $data  = array_change_key_case($data);
        $key   = $where['meta_key'] ?? null;
        $open  = is_string($key) && ! self::any_hidden($table, [ $key ]);
        $plain = [] === preg_grep('/[^a-z0-9_]/', array_map('strval', array_keys($where + $data)));
        if (! $open && (! $plain || array_key_exists('meta_value', $where))) {
            self::refuse('Nothing was written: selecting %s rows by meta_value could reveal the value of a hidden field. Select them by their row id, or add the meta_key of a field that is not hidden.', [ $kind ]);
        }
        $new = $data['meta_key'] ?? null;
        if (null === $new || $open) {
            return;
        }
        $hidden = array_filter($rows, static fn (mixed $row): bool => is_array($row) && ($row['meta_key'] ?? null) !== $new && self::hides_key($kind, $row['meta_key'] ?? null));
        if ([] !== $hidden || count($rows) >= Database_Guard::BEFORE_IMAGE_CAP) {
            self::refuse('Nothing was written: renaming a hidden %s field could open its value through a tool that shows the new name.', [ $kind ]);
        }
    }
}
