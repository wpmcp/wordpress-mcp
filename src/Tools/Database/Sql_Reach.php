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
     * @param list<string>          $stored What the views and functions run, see Stored_Sql.
     * @param array<string, string> $tables Lower case table name => kind, see Table_Copies.
     */
    private function __construct(
        public readonly string $sql,
        public readonly array $stored,
        private readonly array $tables,
        public readonly bool $is_known
    ) {
    }

    /** Not known, and for every guard a reason to refuse, when a definition or the table list cannot be read. */
    public static function of(string $sql): self
    {
        $stored = Stored_Sql::reached_by($sql);
        $tables = null === $stored ? null : Table_Copies::named_in($sql, ...$stored);

        return new self($sql, $stored ?? [], $tables ?? [], null !== $tables);
    }

    /**
     * The tables of these kinds that are named, by lower case name.
     *
     * @return array<string, string>
     */
    public function tables(string ...$kinds): array
    {
        return array_intersect($this->tables, $kinds);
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
