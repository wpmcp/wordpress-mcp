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
    private array $definitions = [];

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
     * The views and routines of one database: name => definitions, '' for
     * one this database user may not see.
     *
     * @return array<string, list<string>>
     * @throws Unclear_Sql
     */
    public function definitions(string $schema): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        if (isset($this->definitions[ $schema ])) {
            return $this->definitions[ $schema ];
        }
        $bodies = [];
        $lists  = [
            $wpdb->prepare('SELECT TABLE_NAME AS name, VIEW_DEFINITION AS body FROM information_schema.VIEWS WHERE TABLE_SCHEMA = %s', $schema),
            $wpdb->prepare('SELECT ROUTINE_NAME AS name, ROUTINE_DEFINITION AS body FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = %s', $schema),
        ];
        foreach ($lists as $list) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; a cached list could miss a new view.
            $rows = $wpdb->get_results($list, ARRAY_A);
            if ('' !== $wpdb->last_error) {
                throw self::not_listed();
            }
            foreach ((array) $rows as $row) {
                if (is_string($row['name'] ?? null)) {
                    $bodies[ $row['name'] ][] = is_string($row['body'] ?? null) ? $row['body'] : '';
                }
            }
        }

        return $this->definitions[ $schema ] = $bodies;
    }

    /**
     * Every name the lists asked for so far hold.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map('strval', array_merge($this->schemas ?? [], ...array_values($this->tables), ...array_map('array_keys', array_values($this->definitions))));
    }

    public static function not_listed(): Unclear_Sql
    {
        return new Unclear_Sql('The query did not run: the database did not list its tables, views or functions, so what the query reads cannot be checked. Try again. If it stays, ask the person who runs the database whether the site\'s database user may read information_schema.');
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
