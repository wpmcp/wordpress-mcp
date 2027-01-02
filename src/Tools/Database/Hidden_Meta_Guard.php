<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Meta\Protected_Meta_Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the values of hidden post meta (names with a leading underscore) out
 * of the database tools until a site administrator opts in (wpmcp-pro#1176).
 *
 * SQL that can read meta_value of a postmeta table runs only when it is a
 * plain lookup, one SELECT in which every postmeta table is limited by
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
    private const VALUE_CONDITION_WORDS = [ 'meta_value', 'meta_key', 'id', 'post_id', 'post_parent', 'and', 'or', 'not', 'in', 'like', 'between', 'is', 'null', 'cast', 'as', 'decimal', 'signed', 'unsigned', 'char' ];

    public static function is_enabled(): bool
    {
        /**
         * Filters whether the database tools may read hidden post meta values.
         *
         * @param bool $allow Default false.
         */
        return true === apply_filters('wpmcp_enable_query_hidden_meta', false);
    }

    /** @throws Opt_In_Required When $sql could read a hidden value and nobody opted in. */
    public static function assert_query_allowed(string $sql): void
    {
        if (self::is_enabled()) {
            return;
        }
        if (self::reads_through_stored_sql($sql)) {
            throw self::refusal('The query did not run: it uses a database view or function that can read hidden post meta fields (names that start with an underscore), or whose definition cannot be checked.');
        }
        if (! self::reads_values($sql)) {
            return;
        }
        $names = self::looked_up_names($sql);
        if (null === $names) {
            throw self::refusal('The query did not run: it could read or reveal the values of hidden post meta fields (names that start with an underscore).');
        }
        foreach ($names as $table => $keys) {
            if (self::any_hidden($table, $keys)) {
                throw self::refusal('The query did not run: it reads the value of a hidden post meta field (a name that starts with an underscore, or a field that holds code).');
            }
        }
    }

    private static function refusal(string $what): Opt_In_Required
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return new Opt_In_Required($what, self::FILTER, '', sprintf(
            'AI cannot switch this on, so ask the person you work for. Without it, use get-post-meta, which also reads the fields a person opened under Hidden fields; product, SEO and page builder fields have their own read tools. query still reads other fields in a plain lookup by name, such as SELECT p.ID, m.meta_value FROM %1$s p JOIN %2$s m ON m.post_id = p.ID WHERE m.meta_key = \'subtitle\' (single quotes, not double), and field names, counts and EXISTS (SELECT 1 ...) that leave meta_value out.',
            $wpdb->posts,
            $wpdb->postmeta
        ));
    }

    // ------------------------------------------------------------------
    // Can this SQL read a value?
    // ------------------------------------------------------------------

    /** Judged under every way the server could split the text, like the option guard. */
    private static function reads_values(string $sql): bool
    {
        foreach ([ false, true ] as $no_backslash_escapes) {
            foreach ([ true, false ] as $strict_double_dash) {
                $tokens = Database_Guard::lex_tokens($sql, $no_backslash_escapes, $strict_double_dash);
                if (null === $tokens ? self::is_postmeta_name($sql) : self::tokens_read_values($tokens)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<int, array{0: string, 1: string}> $tokens */
    private static function tokens_read_values(array $tokens): bool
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
        if ([] === array_filter($words, [ self::class, 'is_postmeta_name' ]) || self::only_describes($tokens)) {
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
            if (Database_Guard::reads_unnamed_columns($code, $i) || (Database_Guard::is_wildcard($code, $i) && ! self::is_posts_wildcard($code, $i))) {
                return true;
            }
        }

        return false;
    }

    /** Copies such as wp_postmeta_backup count as well. */
    private static function is_postmeta_name(string $name): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return false !== stripos($name, 'postmeta') || false !== stripos($name, $wpdb->postmeta);
    }

    /**
     * SHOW, or DESCRIBE/EXPLAIN of a table: answers with the structure only.
     *
     * @param array<int, array{0: string, 1: string}> $tokens
     */
    private static function only_describes(array $tokens): bool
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
     * Whether the star at $i is p.* where p can only be the posts table: each
     * place that does not use p as a qualifier is "<posts> p" or "<posts> AS
     * p", or the posts table itself in a FROM or JOIN.
     *
     * @param list<array{0: string, 1: string}> $code
     */
    private static function is_posts_wildcard(array $code, int $i): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        if ($i < 2 || [ 'p', '.' ] !== $code[ $i - 1 ] || 'id' !== $code[ $i - 2 ][0]) {
            return false;
        }
        $posts = strtolower($wpdb->posts);
        $name  = $code[ $i - 2 ][1];
        $bound = false;
        foreach ($code as $at => $token) {
            if ([ 'id', $name ] !== $token || [ 'p', '.' ] === ($code[ $at + 1 ] ?? null)) {
                continue;
            }
            $before = $code[ $at - 1 ] ?? null;
            $before = [ 'id', 'as' ] === $before ? ($code[ $at - 2 ] ?? null) : $before;
            $table  = $name === $posts && in_array($before, [ [ 'id', 'from' ], [ 'id', 'join' ] ], true);
            if (! $table && [ 'id', $posts ] !== $before) {
                return false;
            }
            $bound = true;
        }

        return $bound;
    }

    /**
     * Whether $sql names a view or stored function, however deep, that reads
     * values of a postmeta table, or one whose text the site's database user
     * may not see.
     */
    private static function reads_through_stored_sql(string $sql): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $tokens = Database_Guard::lex_tokens($sql, false, true);
        if (null !== $tokens && self::only_describes($tokens)) {
            return false;
        }
        $own    = constant('DB_NAME');
        $own    = is_string($own) ? $own : '';
        $bodies = self::stored_sql($own);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live schema list; a view may sit in, or read from, another database.
        $schemas = array_diff(array_filter($wpdb->get_col('SHOW DATABASES'), 'is_string'), [ $own ], Database_Guard::SYSTEM_SCHEMAS);
        $queue   = [ $sql ];
        while ([] !== $queue) {
            $identifiers = Database_Guard::sql_identifiers(array_pop($queue));
            if (null === $identifiers) {
                return true;
            }
            foreach ($schemas as $at => $schema) {
                if (in_array(strtolower($schema), $identifiers, true)) {
                    foreach (self::stored_sql($schema) as $name => $texts) {
                        $bodies[ $name ] = array_merge($bodies[ $name ] ?? [], $texts);
                    }
                    unset($schemas[ $at ]);
                }
            }
            foreach (array_intersect_key($bodies, array_flip(array_map(static fn (string $name): string => 'n:' . $name, $identifiers))) as $name => $texts) {
                foreach ($texts as $text) {
                    if ('' === $text || self::reads_values($text) || (false !== stripos($text, 'return') && self::is_postmeta_name($text))) {
                        return true;
                    }
                    $queue[] = $text;
                }
                unset($bodies[ $name ]);
            }
        }

        return false;
    }

    /**
     * The views and functions of one database: 'n:' and the lower case name
     * (so that no name becomes a numeric key) => definitions
     * ('' for one the database user may not see).
     *
     * @return array<string, list<string>>
     */
    private static function stored_sql(string $schema): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $bodies = [];
        $lists  = [
            $wpdb->prepare('SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = %s', $schema),
            $wpdb->prepare("SELECT ROUTINE_NAME AS name, ROUTINE_DEFINITION AS body FROM information_schema.ROUTINES WHERE ROUTINE_TYPE = 'FUNCTION' AND ROUTINE_SCHEMA = %s", $schema),
        ];
        foreach ($lists as $list) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; a cached list could miss a new view.
            foreach ((array) $wpdb->get_results($list, ARRAY_A) as $row) {
                if (is_string($row['name'] ?? null)) {
                    $bodies[ 'n:' . strtolower($row['name']) ][] = is_string($row['body'] ?? null) ? $row['body'] : '';
                }
            }
        }

        return $bodies;
    }

    // ------------------------------------------------------------------
    // The plain lookup
    // ------------------------------------------------------------------

    /**
     * The meta_key names a plain lookup is limited to, by postmeta table, or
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
        $metas = array_filter($from['tables'], [ self::class, 'is_postmeta_name' ]);
        $names = [];
        foreach ($metas as $alias => $table) {
            $keys = null;
            foreach (array_merge($from['always'], $from['own'][ $alias ]) as $condition) {
                $keys ??= self::named_keys($condition, $alias, 1 === count($metas));
            }
            if (null === $keys || ! self::is_site_postmeta($table)) {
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

    /** A postmeta table of this site or another site of the network, not a copy. */
    private static function is_site_postmeta(string $table): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return strtolower($wpdb->postmeta) === $table || 1 === preg_match('/^' . preg_quote(strtolower($wpdb->base_prefix), '/') . '(\d+_)?postmeta$/D', $table);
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

        if ([] !== array_filter($names, [ self::class, 'is_hidden' ])) {
            return true;
        }
        $marks = implode(', ', array_fill(0, count($names), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $marks is a run of %s; the table and every name are bound.
        $sql = (string) $wpdb->prepare("SELECT DISTINCT BINARY meta_key FROM %i WHERE meta_key IN ({$marks})", $table, ...$names);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the live names decide; prepared on the line above.
        $stored = $wpdb->get_col($sql);

        return '' !== $wpdb->last_error || [] !== array_filter($stored, static fn (mixed $name): bool => is_string($name) && self::is_hidden($name));
    }

    /** Whether the value of this meta key is kept from AI until a person opts in. */
    public static function is_hidden(string $key): bool
    {
        $code = array_map('strtolower', array_merge([], ...array_values(Code_Posts::code_meta_keys())));

        return Protected_Meta_Access::is_protected($key) || Protected_Meta_Access::is_protected(strtolower(trim($key))) || in_array(strtolower(trim($key)), $code, true);
    }

    // ------------------------------------------------------------------
    // Rows other database tools show
    // ------------------------------------------------------------------

    /**
     * Whether the value of $row of $table must not be shown.
     *
     * @param array<array-key, mixed> $row
     */
    public static function hides_row(string $table, array $row): bool
    {
        return self::is_postmeta_name($table) && is_string($row['meta_key'] ?? null) && self::is_hidden($row['meta_key']) && ! self::is_enabled();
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

        if (! self::is_postmeta_name($table) || self::is_enabled()) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the live names decide what is hidden.
        $names = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT BINARY meta_key FROM %i WHERE meta_key IS NOT NULL', $table));

        return array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && self::is_hidden($name)));
    }

    /**
     * $rows of $table with the hidden values masked.
     *
     * @param array<int, mixed> $rows
     * @return array<int, mixed>
     */
    public static function mask_rows(string $table, array $rows): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && array_key_exists('meta_value', $row) && self::hides_row($table, $row)) {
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
        if (! self::is_postmeta_name($table) || self::is_enabled()) {
            return;
        }
        $where = array_change_key_case($where);
        $data  = array_change_key_case($data);
        $key   = $where['meta_key'] ?? null;
        $open  = is_string($key) && ! self::any_hidden($table, [ $key ]);
        $plain = [] === preg_grep('/[^a-z0-9_]/', array_map('strval', array_keys($where + $data)));
        if (! $open && (! $plain || array_key_exists('meta_value', $where))) {
            throw self::refusal('Nothing was written: selecting post meta rows by meta_value could reveal the value of a hidden field. Select them by meta_id, or add the meta_key of a field that is not hidden.');
        }
        $new = $data['meta_key'] ?? null;
        if (null === $new || $open) {
            return;
        }
        $hidden = array_filter($rows, static fn (mixed $row): bool => is_array($row) && ($row['meta_key'] ?? null) !== $new && self::hides_row($table, $row));
        if ([] !== $hidden || count($rows) >= Database_Guard::BEFORE_IMAGE_CAP) {
            throw self::refusal('Nothing was written: renaming a hidden post meta field could open its value through a tool that shows the new name.');
        }
    }
}
