<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional.
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional.

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The space old undo points take: their saved copies in the database and
 * their backup files. Measured in small steps and stopped when the time is
 * up; what was measured by then is a lower bound, and $complete says so.
 */
final class Old_Undo_Points_Size
{
    private function __construct(
        public readonly int $database,
        public readonly int $files,
        public readonly bool $complete
    ) {
    }

    public static function measure(\wpdb $db, Old_Undo_Points $points, float $seconds = 8.0): self
    {
        $until    = microtime(true) + $seconds;
        $database = 0;
        $files    = 0;

        for ($after = ''; [] !== ($sessions = $points->sessions($after, 20)); $after = $sessions[ count($sessions) - 1 ]) {
            $database += self::blobs($db, 'session_id', '%s', $sessions);
            if (microtime(true) >= $until) {
                return new self($database, $files, false);
            }
        }
        for ($below = PHP_INT_MAX; [] !== ($page = $points->loose_page($below)); $below = min(array_column($page, 'id'))) {
            $database += self::blobs($db, 'id', '%d', array_column($page, 'id'));
            if (microtime(true) >= $until) {
                return new self($database, $files, false);
            }
        }
        foreach (self::backup_folders() as $names) {
            foreach ($points->old_operations($names) as $operation_id) {
                $files += File_Backup::backup_dir_bytes($operation_id);
            }
            if (microtime(true) >= $until) {
                return new self($database, $files, false);
            }
        }

        return new self($database, $files, true);
    }

    /**
     * @param literal-string             $mark
     * @param non-empty-list<string|int> $values
     */
    private static function blobs(\wpdb $db, string $column, string $mark, array $values): int
    {
        $in = implode(', ', array_fill(0, count($values), $mark));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- this plugin's own ledger; $in is a list of placeholders, all bound here.
        $bytes = $db->get_var((string) $db->prepare("SELECT SUM(LENGTH(before_blob)) FROM %i WHERE %i IN ({$in})", [ Snapshot_Store::table_name(), $column, ...$values ]));

        return is_numeric($bytes) ? (int) $bytes : 0;
    }

    /**
     * The names of the folders in the backup folder, in pages.
     *
     * @return \Generator<int, non-empty-list<string>>
     */
    private static function backup_folders(): \Generator
    {
        $root = dirname(File_Backup::operation_dir('x'));
        if (! is_dir($root) || ! is_readable($root)) {
            return;
        }
        $names = [];
        foreach (new \DirectoryIterator($root) as $entry) {
            if ($entry->isDot() || $entry->isLink() || ! $entry->isDir()) {
                continue;
            }
            $names[] = $entry->getFilename();
            if (count($names) < Old_Undo_Points::PAGE) {
                continue;
            }
            yield $names;
            $names = [];
        }
        if ([] === $names) {
            return;
        }
        yield $names;
    }
}
