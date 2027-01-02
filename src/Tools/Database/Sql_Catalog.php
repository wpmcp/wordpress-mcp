<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What the database server lists, asked live and once per statement: the
 * databases, their tables, and the text of their views and routines. A list
 * the server does not give is an Unclear_Sql, never an empty one.
 */
final class Sql_Catalog
{
    /** @var array<string, list<string>> */
    private array $tables = [];

    /** @var array<string, array<string, list<string>>> */
    private array $views = [];

    /** @var array<string, array<string, list<string>>> */
    private array $routines = [];

    /** @var list<string>|null */
    private ?array $schemas = null;

    /** The site's own database. */
    public static function own(): string
    {
        $own = constant('DB_NAME');

        return is_string($own) ? $own : '';
    }

    /**
     * Every database this user can see but the site's own. SHOW DATABASES is
     * not used: a server can be set to refuse it.
     *
     * @return list<string>
     * @throws Unclear_Sql
     */
    public function other_schemas(): array
    {
        $this->schemas ??= $this->column('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA');
        if ([] === $this->schemas) {
            throw self::not_listed();
        }

        return array_values(array_filter($this->schemas, static fn (string $name): bool => Sql_Names::lower($name) !== Sql_Names::lower(self::own())));
    }

    /**
     * @return list<string> Tables and views.
     * @throws Unclear_Sql
     */
    public function tables(string $schema): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $this->tables[ $schema ] ??= $this->column((string) $wpdb->prepare('SHOW TABLES FROM %i', $schema));
    }

    /**
     * The views of one database: name => definition, '' for one this
     * database user may not see.
     *
     * @return array<string, list<string>>
     * @throws Unclear_Sql
     */
    public function views(string $schema): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        return $this->views[ $schema ] ??= $this->bodies((string) $wpdb->prepare('SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = %s', $schema));
    }

    /**
     * The functions and procedures of one database that $identifiers can
     * call, as views() gives them.
     *
     * The server compares these names, unlike those of tables, without regard
     * to accents, also in scripts this class knows nothing of. Measured as in
     * Sql_Names: 492 characters from U+00C0 to U+1EF9 stand for a plain
     * letter there, the same ones on both servers. So when a name is not
     * plain, the server is asked which ones match.
     *
     * @param list<string> $identifiers In lower case.
     * @return array<string, list<string>>
     * @throws Unclear_Sql
     */
    public function routines_named(string $schema, array $identifiers): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $this->routines[ $schema ] ??= $this->bodies((string) $wpdb->prepare('SELECT ROUTINE_NAME AS name, ROUTINE_DEFINITION AS body FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = %s', $schema));

        $routines = $this->routines[ $schema ];
        $names    = array_map('strval', array_keys($routines));
        $called   = array_merge([], ...array_values(Sql_Names::resolve($identifiers, $names)));
        // A routine has at most 64 letters. A longer "name" is a quoted text.
        $asked = array_values(array_filter($identifiers, static fn (string $name): bool => strlen($name) <= 256));
        $odd   = [] !== array_filter([ ...$names, ...$asked ], static fn (string $name): bool => ! Sql_Names::is_ascii($name));
        if ($odd && [] !== $names && [] !== $asked) {
            $marks = implode(', ', array_fill(0, count($asked), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $marks is a run of %s; every name is bound.
            $sql = (string) $wpdb->prepare("SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = %s AND ROUTINE_NAME IN ({$marks})", $schema, ...$asked);
            array_push($called, ...$this->column($sql));
        }

        return array_intersect_key($routines, array_flip($called));
    }

    public static function not_listed(): Unclear_Sql
    {
        return new Unclear_Sql('The query did not run: the database did not list its tables, views or functions, so what the query reads cannot be checked. Try again. If it stays, ask the person who runs the database whether the site\'s database user may read information_schema.');
    }

    /**
     * @param string $sql A prepared list of name and body.
     * @return array<string, list<string>>
     * @throws Unclear_Sql
     */
    private function bodies(string $sql): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared by the callers; a cached list could miss a new view.
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if ('' !== $wpdb->last_error) {
            throw self::not_listed();
        }
        $bodies = [];
        foreach ((array) $rows as $row) {
            if (is_string($row['name'] ?? null)) {
                $bodies[ $row['name'] ][] = is_string($row['body'] ?? null) ? $row['body'] : '';
            }
        }

        return $bodies;
    }

    /**
     * @return list<string>
     * @throws Unclear_Sql
     */
    private function column(string $sql): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- fixed or prepared by the callers; a cached list could miss a new table.
        $names = $wpdb->get_col($sql);
        if ('' !== $wpdb->last_error) {
            throw self::not_listed();
        }

        return array_values(array_filter($names, 'is_string'));
    }
}
