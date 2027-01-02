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
     * @param list<string>                $stored  What the views and functions run, see Stored_Sql, and each text in plain letters when that differs.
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
                $named = Stored_Sql::identifiers($text);
                array_push($identifiers, ...$named);
                // A name with a letter the server folds is judged as the plain name as well.
                $plain = array_map([ Sql_Names::class, 'plain' ], $named);
                if ($plain === $named) {
                    continue;
                }
                $stored[] = Sql_Names::plain($text);
                array_push($identifiers, ...$plain);
            }
            $tables = Table_Copies::named_in(array_values(array_unique($identifiers)), $catalog);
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
