<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Notices a write MySQL refused (wordpress-mcp#1932).
 *
 * WordPress answers a refused query with false, and most of its functions
 * pass that on quietly, so a write or an undo could report success with
 * nothing stored. wpdb keeps every failed query of the request in
 * $EZSQL_ERROR, also while errors are suppressed: this reads what was added
 * since a mark.
 */
final class Database_Failures
{
    /** Object types stored in WordPress's own tables. */
    private const CORE_TYPES = [ 'post', 'option', 'term', 'user', 'comment' ];

    /** Where the request's list of failed queries stands now. */
    public static function mark(): int
    {
        return count(self::log());
    }

    /**
     * Throw when the restore of $snapshot had a write refused and its object
     * does not read back as the undo point holds it. An object WPMCP cannot
     * read back counts as not restored. A failed query of somebody else's
     * hook beside a restore that did land is no failure of the undo.
     *
     * An integration that met the refusal itself (an email address taken
     * since) and said so in a warning has answered for it.
     *
     * @param array<array-key, mixed> $snapshot The snapshot as applied.
     * @param bool                    $warned   Whether the restore gave a warning.
     * @throws Mutation_Failed
     */
    public static function assert_restored(int $mark, array $snapshot, bool $warned = false): void
    {
        $type   = is_string($snapshot['object_type'] ?? null) ? $snapshot['object_type'] : '';
        $id     = $snapshot['object_id'] ?? null;
        $core   = in_array($type, self::CORE_TYPES, true);
        $failed = self::writes_since($mark, $core);
        if ([] === $failed || ($warned && ! $core)) {
            return;
        }
        if (Conflict_State::supports($type, $id)) {
            $left = Conflict_State::differences($snapshot, $type, $id);
            $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
            $keys = $data[ Conflict_State::RESTORE_KEYS ] ?? null;
            if ('post' === $type && is_array($keys)) {
                $left = array_filter($left, static fn (string $key): bool => in_array($key, $keys, true));
            }
            if ([] === $left) {
                return;
            }
        }
        throw new Mutation_Failed(sprintf(
            'The database refused part of the restore (%s), so it is not done. The undo point is kept: run the undo again once the database works.',
            esc_html($failed[0]['error'])
        ));
    }

    /**
     * Throw when a write of this object's own row in a core table was
     * refused, so a change that was not stored is never reported as made.
     *
     * @throws Mutation_Failed
     */
    public static function assert_written(int $mark, string $type, mixed $id): void
    {
        if (! in_array($type, self::CORE_TYPES, true) || ! is_scalar($id) || '' === (string) $id) {
            return;
        }
        foreach (self::writes_since($mark, true) as $failure) {
            if (1 === preg_match('/(?<![\w-])' . preg_quote((string) $id, '/') . '(?![\w-])/', $failure['query'])) {
                throw new Mutation_Failed(sprintf(
                    'The database refused the change (%s), so it was not made, or only in part. Read the object back before you retry.',
                    esc_html($failure['error'])
                ));
            }
        }
    }

    /**
     * The refused writes since $mark. A table that is not there is another
     * plugin's fault, not a failed write of ours, unless it is a core one.
     *
     * @return list<array{query: string, error: string}>
     */
    private static function writes_since(int $mark, bool $core_only): array
    {
        $db   = $GLOBALS['wpdb'] ?? null;
        $core = $db instanceof \wpdb ? array_map('strval', array_values($db->tables('all'))) : [];
        $out  = [];
        foreach (array_slice(self::log(), $mark) as $entry) {
            $query = is_array($entry) && is_string($entry['query'] ?? null) ? $entry['query'] : '';
            $error = is_array($entry) && is_string($entry['error_str'] ?? null) ? $entry['error_str'] : '';
            if (1 !== preg_match('/^\s*(?:INSERT|REPLACE|UPDATE|DELETE)\s+(?:LOW_PRIORITY\s+|DELAYED\s+|IGNORE\s+|INTO\s+|FROM\s+)*`?([\w$-]+)`?/i', $query, $m)) {
                continue;
            }
            $is_core = in_array($m[1], $core, true);
            if ($is_core || (! $core_only && ! str_contains($error, "doesn't exist"))) {
                $out[] = [ 'query' => $query, 'error' => '' === $error ? 'no reason given' : $error ];
            }
        }

        return $out;
    }

    /** @return array<array-key, mixed> */
    private static function log(): array
    {
        $log = $GLOBALS['EZSQL_ERROR'] ?? null;

        return is_array($log) ? $log : [];
    }
}
