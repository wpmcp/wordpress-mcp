<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Everything one statement of the query tool can reach: its own text, the
 * views and stored functions behind it, and the closed tables and copies of
 * them any of those name. Looked up once and shared by all guards.
 */
final class Sql_Reach
{
    /**
     * @param list<string>                $stored  What the views and functions run, see Stored_Sql.
     * @param array<string, list<string>> $tables  Table name as written, in lower case => kinds, see Table_Copies.
     * @param string|null                 $problem Why the statement cannot be judged: for every guard a reason to refuse.
     */
    private function __construct(
        public readonly string $sql,
        public readonly array $stored,
        private readonly array $tables,
        public readonly Sql_Catalog $catalog,
        public readonly ?string $problem = null
    ) {
    }

    public static function of(string $sql): self
    {
        $catalog = new Sql_Catalog();
        try {
            $stored      = Stored_Sql::reached_by($sql, $catalog);
            $identifiers = [];
            foreach ([ $sql, ...$stored ] as $text) {
                array_push($identifiers, ...Stored_Sql::identifiers($text));
            }
            $identifiers = array_values(array_unique($identifiers));
            $tables      = Table_Copies::named_in($identifiers, $catalog);
            $unclear     = Sql_Names::unclear($identifiers, $catalog->names());
            if (null !== $unclear) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by Sql_Reach and sent as text in a tool answer.
                throw new Unclear_Sql(sprintf('The query did not run: the name "%s" has a letter the database can read as another one. Write it with plain letters (a to z), or exactly as the database lists it.', $unclear));
            }
        } catch (Unclear_Sql $e) {
            return new self($sql, [], [], $catalog, $e->getMessage());
        }

        return new self($sql, $stored, $tables, $catalog);
    }

    /**
     * The tables of these kinds that are named => the first of the kinds.
     *
     * @return array<string, string>
     */
    public function tables(string ...$kinds): array
    {
        return array_map(static fn (array $found): string => $found[0], $this->table_kinds(...$kinds));
    }

    /**
     * The tables of these kinds that are named => all of the kinds each has.
     *
     * @return array<string, non-empty-list<string>>
     */
    public function table_kinds(string ...$kinds): array
    {
        return array_filter(array_map(static fn (array $found): array => array_values(array_intersect($found, $kinds)), $this->tables));
    }

    /**
     * Whether the statement, or anything stored behind it, passes $test.
     *
     * @param callable(string): bool $test
     */
    public function any(callable $test): bool
    {
        foreach ([ $this->sql, ...$this->stored ] as $text) {
            if ($test($text)) {
                return true;
            }
        }

        return false;
    }
}
