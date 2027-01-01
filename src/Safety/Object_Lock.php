<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Per-object mutation locks (wpmcp-pro#225): MySQL named locks (GET_LOCK)
 * that serialize WPMCP's own writes and undos of one object.
 *
 * A write holds the lock of its object from the edit-lock and freshness
 * checks through the snapshot, the write, the verify step and any automatic
 * recovery; an undo holds the locks of every object it restores while it
 * rechecks conflicts and restores. So two WPMCP requests can never both pass
 * a hash check and then both write: the second waits, rechecks and is
 * refused as stale.
 *
 * The boundary, stated plainly: only WPMCP takes these locks. Elementor's
 * editor, the block editor, WordPress core, other plugins and direct database
 * writes do not, so they can still write between WPMCP's final check and its
 * write. Hash checks, WordPress edit locks and post-write verification narrow
 * that window; they do not close it.
 *
 * - Names are namespaced per database, table prefix and site (blog id), so
 *   two installs on one MySQL server, or two sites of a network, never share
 *   a lock. MySQL caps a lock name at 64 characters, so the name is a hash.
 * - Several locks are always taken in one deterministic order (sorted by
 *   name), so two requests locking the same objects cannot deadlock.
 * - Re-entrant within one request: a nested hold of a lock this request
 *   already has is counted, not asked of MySQL again.
 * - Released in a finally block; MySQL also releases them when the
 *   connection ends (a fatal error or a killed request).
 * - A lock not granted within the wait (the wpmcp_object_lock_wait filter,
 *   seconds) refuses the write before anything is changed.
 */
final class Object_Lock
{
    /** Seconds a write waits for another WPMCP write of the same object. */
    public const WAIT = 10;

    /** The object type under which a session undo locks its session id, so its undo points are not deleted while it runs. */
    public const SESSION = 'undo_session';

    /** @var array<string, int> Lock name => how many nested holds this request has. */
    private static array $held = [];

    /** The lock name for one object on the current site. */
    public static function name(string $object_type, int|string $object_id): string
    {
        $db_name = defined('DB_NAME') ? constant('DB_NAME') : '';
        $site    = (is_string($db_name) ? $db_name : '') . '|' . self::db()->prefix . '|' . (string) get_current_blog_id();

        return 'wpmcp_obj_' . substr(hash('sha256', $site . '|' . $object_type . '|' . (string) $object_id), 0, 40);
    }

    /**
     * Run $work holding the locks of every listed object, taken in sorted
     * order and released afterwards, also when $work throws.
     *
     * @template T
     * @param array<int, array{0: string, 1: int|string}> $objects [object_type, object_id] pairs.
     * @param callable(): T $work
     * @return T
     * @throws Object_Locked When a lock is not granted within the wait; nothing was run.
     */
    public static function hold(array $objects, callable $work): mixed
    {
        $names = self::acquire($objects);
        try {
            return $work();
        } finally {
            self::release($names);
        }
    }

    /**
     * Take the locks of $objects in deterministic order. On a timeout every
     * lock this call took is released again before Object_Locked is thrown.
     *
     * @param array<int, array{0: string, 1: int|string}> $objects
     * @param int|null $wait Seconds to wait for each lock; null for the site's own wait.
     * @return array<int, string> The names taken, for release().
     * @throws Object_Locked
     */
    public static function acquire(array $objects, ?int $wait = null): array
    {
        $db    = self::db();
        $names = [];
        foreach ($objects as $object) {
            $names[ self::name($object[0], $object[1]) ] = $object;
        }
        ksort($names, SORT_STRING);

        if (null === $wait) {
            $wait_filtered = apply_filters('wpmcp_object_lock_wait', self::WAIT);
            $wait          = max(0, is_numeric($wait_filtered) ? (int) $wait_filtered : self::WAIT);
        }
        $taken = [];
        foreach ($names as $name => $object) {
            if (isset(self::$held[ $name ])) {
                ++self::$held[ $name ];
                $taken[] = $name;
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock; no API exists.
            $granted = '1' === (string) $db->get_var((string) $db->prepare('SELECT GET_LOCK(%s, %d)', $name, $wait));
            if (! $granted) {
                self::release($taken);
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                throw new Object_Locked(new \WP_Error(
                    'object_lock_timeout',
                    sprintf(
                        'Another WPMCP write or undo of %s %s is still running, and it did not finish within %d seconds. Nothing was changed. Re-read it and retry.',
                        $object[0],
                        (string) $object[1],
                        $wait
                    ),
                    [ 'status' => 409, 'object_type' => $object[0], 'object_id' => $object[1] ]
                ));
                // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
            }
            self::$held[ $name ] = 1;
            $taken[]             = $name;
        }

        return $taken;
    }

    /**
     * Release names taken by acquire(), newest first. A nested hold only
     * drops its count; the MySQL lock goes with the outermost release.
     *
     * @param array<int, string> $names
     */
    public static function release(array $names): void
    {
        $db = self::db();
        foreach (array_reverse($names) as $name) {
            if (! isset(self::$held[ $name ])) {
                continue;
            }
            if (--self::$held[ $name ] > 0) {
                continue;
            }
            unset(self::$held[ $name ]);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock; no API exists.
            $db->query((string) $db->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /** Whether this request holds the lock of the object now. */
    public static function is_held(string $object_type, int|string $object_id): bool
    {
        return isset(self::$held[ self::name($object_type, $object_id) ]);
    }

    /**
     * Whether any connection holds the object's lock (IS_USED_LOCK), for
     * tests and diagnostics.
     */
    public static function is_locked_anywhere(string $object_type, int|string $object_id): bool
    {
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock state; no API exists.
        return null !== $db->get_var((string) $db->prepare('SELECT IS_USED_LOCK(%s)', self::name($object_type, $object_id)));
    }

    /**
     * The objects a set of ledger rows restores, as lockable pairs: one per
     * object, from each row's snapshot.
     *
     * @param array<mixed> $rows
     * @return array<int, array{0: string, 1: int|string}>
     */
    public static function objects_of_rows(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : null;
            // Ledger rows read straight from the table (a session's rows)
            // carry the stored blob, not the decoded snapshot: decode it, or
            // the objects they restore go unlocked (wpmcp-pro#293).
            if (null === $snapshot && is_string($row['before_blob'] ?? null)) {
                try {
                    $snapshot = Snapshot::unserialize($row['before_blob']);
                } catch (\RuntimeException $e) {
                    // An unreadable row restores nothing, so it needs no lock.
                    unset($e);
                }
            }
            $snapshot = is_array($snapshot) ? $snapshot : [];
            $type     = $snapshot['object_type'] ?? null;
            $id       = $snapshot['object_id'] ?? null;
            if (! is_string($type) || '' === $type || ! (is_int($id) || is_string($id))) {
                continue;
            }
            $out[ $type . ':' . (string) $id ] = [ $type, $id ];
            // A creation's undo takes the object itself away, so an edit of
            // it waits too (wordpress-mcp#1917).
            foreach (Creation_Targets::of($snapshot) as $target) {
                $out[ $target[0] . ':' . (string) $target[1] ] = $target;
            }
        }

        return array_values($out);
    }

    private static function db(): \wpdb
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }

        return $db;
    }
}
