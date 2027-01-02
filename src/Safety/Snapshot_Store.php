<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches brief's public interface).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches brief's public interface).

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/** @api pro */
class Snapshot_Store
{
    /**
     * Snapshots kept per site by default.
     *
     * The single source of truth for the number. history_limit() below is
     * the only reader; nothing else decides the cap.
     * @api pro
     */
    public const DEFAULT_HISTORY_LIMIT = 20;

    /**
     * Rows a single prune() call may delete.
     *
     * The cap is a bound on the work one write does, not on the history: a
     * site that arrives with a deeper table catches up over the next few
     * writes instead of loading every excess operation_id into memory,
     * deleting an unbounded number of LONGBLOB rows and walking one backup
     * directory per row inside the request that triggered it.
     * @api pro
     */
    public const PRUNE_BATCH_LIMIT = 200;

    /**
     * Retention depth carried over from an install that predates the flat
     * cap. Zero on every install that has nothing to carry, which is every
     * fresh one. See ensure_retention_floor().
     * @api pro
     */
    public const HISTORY_FLOOR_OPTION = 'wpmcp_snapshot_history_floor';

    /**
     * The highest ledger row id that existed when this build first set up
     * the table (ensure_legacy_floor()). A row at or below it without a
     * conflict fingerprint was recorded by released 2.0.x and is labelled
     * legacy; one above it, missing_fingerprint. Either way historical
     * conflict detection is unavailable and only an approved restore
     * applies it (Rollback_Conflicts): the floor is a label, never a safety
     * decision. Write-locked against the option tools (Option_Guard) all
     * the same.
     * @api pro
     */
    public const LEGACY_FLOOR_OPTION = 'wpmcp_snapshot_legacy_floor';

    /**
     * The highest ledger row id there was when a version that fingerprints
     * terms, users, orders and the rest first set up this table: rows up to
     * it may have no fingerprint because of their age. 0 on a fresh install.
     * @api pro
     */
    public const CHECKED_SINCE_OPTION = 'wpmcp_snapshot_checked_since';

    /** Open hold_pruning() scopes; prune() is a no-op while any is open. */
    private static int $prune_holds = 0;

    /**
     * Run $work with pruning suspended, so one multi-write operation keeps
     * every undo point it writes. Without the hold, an import that writes
     * more rows than history_limit() would prune its own oldest snapshots
     * mid-run and rollback-session would then undo only part of it. The
     * next write outside the hold prunes as usual, by whole sessions (see
     * prune()), so the finished run is kept whole.
     *
     * @return mixed Whatever $work returns.
     * @api pro
     */
    public static function hold_pruning(callable $work)
    {
        self::$prune_holds++;
        try {
            return $work();
        } finally {
            self::$prune_holds--;
        }
    }

    /** @api pro */
    public static function table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'wpmcp_snapshots';
    }

    /** @api pro */
    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            operation_id CHAR(36) NOT NULL,
            session_id CHAR(36) NOT NULL,
            object_type VARCHAR(32) NOT NULL,
            object_id BIGINT(20) UNSIGNED NOT NULL,
            object_ref VARCHAR(191) NOT NULL DEFAULT '',
            tool_name VARCHAR(64) NOT NULL,
            args_hash CHAR(64) NOT NULL,
            before_blob LONGBLOB NOT NULL,
            user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            rolled_back_at DATETIME NULL DEFAULT NULL,
            after_hash CHAR(64) NULL DEFAULT NULL,
            before_hash CHAR(64) NULL DEFAULT NULL,
            undo_claim CHAR(36) NULL DEFAULT NULL,
            PRIMARY KEY (id),
            KEY operation_id (operation_id),
            KEY session_id (session_id),
            KEY undo_claim (undo_claim)
        ) {$charset};");

        // Stamp the retention floor while we know what the table looks like:
        // zero for a fresh install, the existing depth for a site that is
        // being reactivated after an upgrade with history already in it.
        self::ensure_retention_floor();
        self::ensure_legacy_floor();
        self::ensure_checked_since();
    }

    /** Stamp CHECKED_SINCE_OPTION once, with the highest ledger row there is now. */
    private static function ensure_checked_since(): void
    {
        if (false !== get_option(self::CHECKED_SINCE_OPTION, false)) {
            return;
        }
        $wpdb = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the mark must be the live maximum.
        $max = $wpdb->get_var((string) $wpdb->prepare('SELECT MAX(id) FROM %i', self::table_name()));
        add_option(self::CHECKED_SINCE_OPTION, is_numeric($max) ? (int) $max : 0, '', false);
    }

    /**
     * The legacy floor (LEGACY_FLOOR_OPTION), stamped once with the highest
     * row id in the table: 0 on a fresh install, the existing history on an
     * upgrade. Missing (never stamped, or deleted) it is stamped now, which
     * only ever counts more rows as legacy. Null when the floor cannot be
     * read (no database handle, or the query failed): nothing is stamped,
     * so it is never silently taken as 0, and the next call tries again.
     * The floor only labels undo points without a fingerprint (legacy or
     * missing_fingerprint, Rollback_Conflicts); it never decides whether
     * one is restored.
     * @api pro
     */
    public static function ensure_legacy_floor(): ?int
    {
        $stored = get_option(self::LEGACY_FLOOR_OPTION, false);
        if (is_numeric($stored)) {
            return max(0, (int) $stored);
        }
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return null;
        }
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the floor must be the live maximum.
        $max    = $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', self::table_name()));
        $failed = '' !== $wpdb->last_error;
        $wpdb->suppress_errors($suppressed);
        // MAX(id) of an empty table is NULL without an error: floor 0. Any
        // error, or a value that is not a number, leaves the floor unknown.
        if ($failed || (null !== $max && ! is_numeric($max))) {
            return null;
        }
        $floor = null === $max ? 0 : (int) $max;
        delete_option(self::LEGACY_FLOOR_OPTION);
        add_option(self::LEGACY_FLOOR_OPTION, $floor, '', true);

        return $floor;
    }

    /**
     * Whether a ledger row was recorded before this build set up the table
     * (at or below the legacy floor); null when the floor is unknown.
     *
     * @param array<array-key, mixed> $row
     * @api pro
     */
    public static function predates_legacy_floor(array $row): ?bool
    {
        $floor = self::ensure_legacy_floor();
        if (null === $floor) {
            return null;
        }
        $id = $row['id'] ?? 0;

        return is_numeric($id) && (int) $id > 0 && (int) $id <= $floor;
    }

    /**
     * The object_id column is a BIGINT UNSIGNED, so it can only ever store a
     * numeric post/user/etc ID. Object types identified by a string (e.g.
     * 'option', keyed by option name) have no numeric ID to put there, so the
     * column is 0 for those rows and the identity goes in object_ref instead
     * (see object_ref()). Existing consumers (List_Operations, History_Page)
     * already (int)-cast this column, so this is backward compatible.
     */
    private static function db_object_id(array $snapshot): int
    {
        return is_int($snapshot['object_id']) ? $snapshot['object_id'] : 0;
    }

    /**
     * Longest object_ref the column holds (VARCHAR(191), utf8mb4 index safe).
     *
     * @api pro
     */
    public const OBJECT_REF_MAX = 191;

    /**
     * The code a write into another user's session is refused with (issue #1267).
     *
     * @api pro
     */
    public const SESSION_NOT_OWNED = 'session_not_owned';

    /**
     * What the ledger row names as its object when it has no numeric id
     * (issue #723): the caller's own label when it gave one (a plugin file,
     * a file path, a cron hook), else the string object_id the snapshot is
     * keyed by (a term key, an option or table name). Empty for a row with a
     * numeric id and no label, which already says what it changed.
     * @api pro
     */
    public static function object_ref(array $snapshot, string $explicit = ''): string
    {
        $ref = $explicit;
        $id  = $snapshot['object_id'] ?? null;
        if ('' === $ref && is_string($id)) {
            $ref = $id;
        }
        if ('0' === $ref) {
            $ref = '';
        }
        return function_exists('mb_substr') ? mb_substr($ref, 0, self::OBJECT_REF_MAX) : substr($ref, 0, self::OBJECT_REF_MAX);
    }

    /**
     * The tool name a ledger row is filed under: the short name, without the
     * ability namespace (issue #723). A few tools passed "wpmcp/<name>", so
     * their rows read differently from every other row and a tool_name
     * filter on the short name missed them.
     * @api pro
     */
    public static function short_tool_name(string $tool_name): string
    {
        return (string) preg_replace('#^wpmcp/#', '', $tool_name);
    }

    /**
     * Persist the undo point for one mutation.
     *
     * Raises rather than returning 0 on failure. The previous version
     * ignored the insert's return value and handed back (int) $wpdb->insert_id,
     * which is 0 when nothing was written - and Safe_Mutation read that as
     * success and ran the write anyway. The result was a mutation that
     * reported a real-looking operation_id while its snapshot row did not
     * exist, so list-operations was empty and rollback quietly restored
     * nothing. A backup that fails loudly is recoverable; one that fails
     * silently is worse than none, because it is trusted.
     *
     * @throws Mutation_Failed When the snapshot row could not be written, or
     *                         the session belongs to another user.
     * @api pro
     */
    public static function save(string $operation_id, string $session_id, array $snapshot, string $tool_name, string $args_hash, string $object_ref = ''): int
    {
        global $wpdb;

        // While a plan runs, every undo point goes under the plan's own
        // session, so one undo reverts the whole plan (issue #1134). A write
        // that names no session goes under its connection's own, whichever
        // recorder saves it: Safe_Mutation, or a creation recorder that
        // calls here itself (wordpress-mcp#1905).
        $session_id = Session_Id::record_under($session_id);

        // Every undo point is written here, so this is where a write into a
        // session the caller may not add to is refused (issue #461). Safe_Mutation
        // saves before it writes, and the creation recorders undo their
        // creation when this throws, so nothing is left changed.
        self::assert_session_writable($session_id);

        $row = [
            'operation_id' => $operation_id,
            'session_id'   => $session_id,
            'object_type'  => $snapshot['object_type'],
            'object_id'    => self::db_object_id($snapshot),
            'object_ref'   => self::object_ref($snapshot, $object_ref),
            'tool_name'    => self::short_tool_name($tool_name),
            'args_hash'    => $args_hash,
            'before_blob'  => Snapshot::serialize($snapshot),
            'user_id'      => get_current_user_id(),
            'created_at'   => current_time('mysql', true),
        ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wpmcp_snapshots is this plugin's own table; the undo point must be written directly.
        $written = $wpdb->insert(self::table_name(), $row);
        if (false === $written && false !== stripos((string) $wpdb->last_error, 'object_ref')) {
            // A table that predates the object_ref column (Site_Tables has
            // not upgraded this site yet): the undo point matters more than
            // its label, so it is written without one.
            unset($row['object_ref']);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wpmcp_snapshots is this plugin's own table; the undo point must be written directly.
            $written = $wpdb->insert(self::table_name(), $row);
        }

        if (false === $written) {
            throw new Mutation_Failed(
                'The change was not made: its undo point could not be saved'
                    . ($wpdb->last_error ? ' (' . esc_html($wpdb->last_error) . ')' : '') . '.'
            );
        }

        $row_id = $wpdb instanceof \wpdb ? $wpdb->insert_id : 0;
        self::restart_pruned_session($session_id, $row_id);
        Operation_Context::recorded_under($operation_id, $session_id);
        Creation_Targets::noted($operation_id, $snapshot);
        Own_Changes::on_rows($snapshot);

        return $row_id;
    }

    /**
     * Rewrite a persisted undo point, for a write that only learns after it
     * ran what its undo must also cover (the rows a host plugin's hooks
     * added, the id the host assigned). The row's object identity follows
     * the snapshot, object_ref included (issue #777): a create keyed on
     * ":0" before the write is listed under the id the host assigned once
     * the recorder re-keys it. $object_ref is the caller's own label, as
     * passed to save(), so a labelled row keeps its label. Loud on failure,
     * like save().
     *
     * @throws Mutation_Failed When the snapshot row could not be rewritten.
     * @api pro
     */
    public static function update_snapshot(string $operation_id, array $snapshot, string $object_ref = ''): void
    {
        global $wpdb;
        $fields = [
            'object_id'   => self::db_object_id($snapshot),
            'object_ref'  => self::object_ref($snapshot, $object_ref),
            'before_blob' => Snapshot::serialize($snapshot),
        ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; the undo point must be written directly.
        $written = $wpdb->update(self::table_name(), $fields, [ 'operation_id' => $operation_id ]);
        if (false === $written && false !== stripos((string) $wpdb->last_error, 'object_ref')) {
            // A table that predates the object_ref column, as in save().
            unset($fields['object_ref']);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; the undo point must be written directly.
            $written = $wpdb->update(self::table_name(), $fields, [ 'operation_id' => $operation_id ]);
        }

        if (false === $written) {
            throw new Mutation_Failed(
                'The change was made, but its undo point could not be completed'
                    . ($wpdb->last_error ? ' (' . esc_html($wpdb->last_error) . ')' : '') . '.'
            );
        }
    }

    /**
     * Record the fingerprint an operation's write left on its object
     * (Conflict_State, wpmcp-pro#225): a later undo compares it with the
     * object now and refuses, or skips, when they differ. Quiet when the
     * table predates the column (Site_Tables has not upgraded this site
     * yet): the undo point then reads as unchecked, as before.
     * @api pro
     */
    public static function set_after_hash(string $operation_id, string $hash, ?string $before = null): void
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return;
        }
        $fields = [ 'after_hash' => $hash ];
        if (null !== $before) {
            $fields['before_hash'] = $before;
        }
        $suppress = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger.
        $wpdb->update(self::table_name(), $fields, [ 'operation_id' => $operation_id ]);
        $wpdb->suppress_errors($suppress);
    }

    /**
     * The fingerprint of the object before a ledger row's write, or null.
     *
     * @param array<array-key, mixed> $row
     * @api pro
     */
    public static function before_hash(array $row): ?string
    {
        $hash = $row['before_hash'] ?? null;
        return is_string($hash) && 64 === strlen($hash) ? $hash : null;
    }

    /**
     * The fingerprint a ledger row's write left, or null when none was recorded.
     *
     * @param array<array-key, mixed> $row
     * @api pro
     */
    public static function after_hash(array $row): ?string
    {
        $hash = $row['after_hash'] ?? null;
        return is_string($hash) && 64 === strlen($hash) ? $hash : null;
    }

    /**
     * Ledger rows written for the same object after row $after_id and not
     * undone: the later operations an undo of that row would overwrite.
     * A row that holds what an undo took away is no change to the object, so
     * it is left out (Undo_Recovery).
     * Newest first, at most $limit, blobs not loaded.
     *
     * @return array<int, array<string, mixed>>
     * @api pro
     */
    public static function later_operations(string $object_type, int|string $object_id, int $after_id, int $limit = 20): array
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return [];
        }
        if (is_int($object_id) || ctype_digit($object_id)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, operation_id, session_id, tool_name, user_id, created_at, after_hash FROM %i WHERE object_type = %s AND object_id = %d AND id > %d AND rolled_back_at IS NULL AND tool_name <> %s ORDER BY id DESC LIMIT %d',
                self::table_name(),
                $object_type,
                (int) $object_id,
                $after_id,
                Undo_Recovery::TOOL,
                $limit
            ), ARRAY_A);
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, operation_id, session_id, tool_name, user_id, created_at, after_hash FROM %i WHERE object_type = %s AND object_ref = %s AND id > %d AND rolled_back_at IS NULL AND tool_name <> %s ORDER BY id DESC LIMIT %d',
                self::table_name(),
                $object_type,
                $object_id,
                $after_id,
                Undo_Recovery::TOOL,
                $limit
            ), ARRAY_A);
        }

        $out = [];
        foreach ($rows ?? [] as $row) {
            $out[] = array_combine(array_map('strval', array_keys($row)), array_values($row));
        }

        return $out;
    }

    /**
     * The posts live creations made: post id => operation id, newest last.
     *
     * @param list<string> $types The creation types.
     * @return array<int, string>
     */
    public static function live_creations(array $types): array
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return [];
        }
        $out = [];
        foreach ($types as $type) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT object_id, operation_id FROM %i WHERE object_type = %s AND rolled_back_at IS NULL ORDER BY id', self::table_name(), $type), ARRAY_A);
            foreach ($rows ?? [] as $row) {
                if (is_numeric($row['object_id'] ?? null) && is_string($row['operation_id'] ?? null)) {
                    $out[ (int) $row['object_id'] ] = $row['operation_id'];
                }
            }
        }

        return $out;
    }

    /** The id of the newest ledger row, 0 when there is none. */
    public static function newest_id(): int
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
        $id = $wpdb instanceof \wpdb ? $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i', self::table_name())) : 0;
        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * The id of the newest operation on an object, older than row $before_id,
     * that was undone after $since (GMT, as stored), or ''.
     */
    public static function undone_since(string $object_type, int|string $object_id, int $before_id, string $since): string
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb || '' === $since) {
            return '';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
        return (string) $wpdb->get_var($wpdb->prepare(
            'SELECT operation_id FROM %i WHERE object_type = %s AND %i = %s AND id < %d AND rolled_back_at > %s ORDER BY id DESC LIMIT 1',
            self::table_name(),
            $object_type,
            is_int($object_id) || ctype_digit($object_id) ? 'object_id' : 'object_ref',
            (string) $object_id,
            $before_id,
            $since
        ));
    }

    /**
     * Every operation undone_since() looks among, newest first, at most $limit.
     *
     * @return list<string>
     */
    public static function all_undone_since(string $object_type, int|string $object_id, int $before_id, string $since, int $limit): array
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb || '' === $since) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
        $ids = $wpdb->get_col($wpdb->prepare(
            'SELECT operation_id FROM %i WHERE object_type = %s AND %i = %s AND id < %d AND rolled_back_at > %s ORDER BY id DESC LIMIT %d',
            self::table_name(),
            $object_type,
            is_int($object_id) || ctype_digit($object_id) ? 'object_id' : 'object_ref',
            (string) $object_id,
            $before_id,
            $since,
            $limit
        ));

        return array_values(array_filter($ids, 'is_string'));
    }

    /**
     * The before-images of every undone operation on one object.
     *
     * @return list<string>
     */
    public static function undone_blobs(string $object_type, int $object_id): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; must see live rows.
        $blobs = $wpdb->get_col($wpdb->prepare(
            'SELECT before_blob FROM %i WHERE object_type = %s AND object_id = %d AND rolled_back_at IS NOT NULL',
            self::table_name(),
            $object_type,
            $object_id
        ));

        return array_values(array_filter($blobs, 'is_string'));
    }

    /** @api pro */
    public static function get_by_operation(string $operation_id): ?array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; reads back undo state that must never be stale.
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE operation_id = %s', self::table_name(), $operation_id), ARRAY_A);
        if (! $row) {
            return null;
        }
        $row['snapshot'] = Snapshot::unserialize($row['before_blob']);
        return $row;
    }

    /**
     * When this ledger row's operation was undone (UTC), or null while it
     * has not been (issue #593). A row read without the column (INDEX_COLUMNS)
     * reads as not undone.
     * @api pro
     */
    public static function rolled_back_at(array $row): ?string
    {
        $at = $row['rolled_back_at'] ?? null;
        return null === $at || '' === $at ? null : (string) $at;
    }

    /**
     * Record that an operation was undone, unless it already is (issue
     * #593). Atomic: the rows are claimed only while rolled_back_at is still
     * empty, so of two undos racing for one operation exactly one wins and
     * the other restores nothing. Every ledger row of the operation is
     * claimed together. The claim stays open until finish_rollback() or
     * release_rollback(); one whose request ended before either is released
     * by release_interrupted() (wordpress-mcp#1931).
     *
     * @return bool True when this call claimed the operation, false when it
     *              was already undone or has no ledger row.
     * @throws Mutation_Failed When the claim could not be written: the undo
     *                         is refused rather than left unrecorded.
     * @api pro
     */
    public static function claim_rollback(string $operation_id): bool
    {
        $wpdb = self::db();
        $token = self::open_claim($operation_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the claim must be one atomic conditional write.
        $claimed = $wpdb->query((string) $wpdb->prepare(
            "UPDATE %i SET rolled_back_at = %s, undo_claim = NULLIF(%s, '') WHERE operation_id = %s AND rolled_back_at IS NULL",
            self::table_name(),
            current_time('mysql', true),
            $token,
            $operation_id
        ));
        if (! is_int($claimed) || $claimed < 1) {
            self::close_claim($operation_id);
        }
        return self::claimed($claimed) > 0;
    }

    /**
     * Claim ledger rows by row id, for rollback-session, which undoes a
     * session row by row. Same atomic semantics as claim_rollback(): true
     * only when every given row was still unclaimed and this call claimed
     * it. On a partial claim (a concurrent undo took some of them) the rows
     * this call stamped are released again and false is returned, so the
     * caller restores nothing.
     *
     * @param int[] $ids
     * @throws Mutation_Failed When the claim could not be written.
     * @api pro
     */
    public static function claim_rows(array $ids): bool
    {
        $wpdb = self::db();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ([] === $ids) {
            return false;
        }
        $at    = current_time('mysql', true);
        $key   = self::claim_key($ids);
        $token = self::open_claim($key);
        // "%d, %d, ..." for the ids: a literal placeholder list, never data.
        $in = implode(', ', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; $in is a list of %d placeholders, all bound on this line.
        $affected = $wpdb->query((string) $wpdb->prepare("UPDATE %i SET rolled_back_at = %s, undo_claim = NULLIF(%s, '') WHERE id IN ({$in}) AND rolled_back_at IS NULL", array_merge([ self::table_name(), $at, $token ], $ids)));
        if ($affected === count($ids)) {
            return true;
        }
        self::close_claim($key);
        $claimed = self::claimed($affected);
        if ($claimed > 0) {
            // The same shape as the claim; releases only the rows this call stamped.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; $in is a list of %d placeholders, all bound on this line.
            $wpdb->query((string) $wpdb->prepare("UPDATE %i SET rolled_back_at = NULL, undo_claim = NULL WHERE id IN ({$in}) AND rolled_back_at = %s", array_merge([ self::table_name() ], $ids, [ $at ])));
        }
        return false;
    }

    /**
     * Release a claim whose restore then failed, so the operation stays
     * restorable: by operation id (claim_rollback()) or by row ids
     * (claim_rows()).
     *
     * @param int[] $ids
     * @api pro
     */
    public static function release_rollback(string $operation_id, array $ids = []): void
    {
        $wpdb = self::db();
        if ('' !== $operation_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger.
            $wpdb->query((string) $wpdb->prepare('UPDATE %i SET rolled_back_at = NULL, undo_claim = NULL WHERE operation_id = %s', self::table_name(), $operation_id));
            self::close_claim($operation_id);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ([] !== $ids) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; one %d per id, all bound on this line.
            $wpdb->query((string) $wpdb->prepare('UPDATE %i SET rolled_back_at = NULL, undo_claim = NULL WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', array_merge([ self::table_name() ], $ids)));
            self::close_claim(self::claim_key($ids));
        }
    }

    /**
     * The claimed undo is complete: its rows stay undone for good. By
     * operation id or by row ids, as release_rollback().
     *
     * @param int[] $ids
     * @api pro
     */
    public static function finish_rollback(string $operation_id, array $ids = []): void
    {
        $wpdb = self::db();
        if ('' !== $operation_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger.
            $wpdb->query((string) $wpdb->prepare('UPDATE %i SET undo_claim = NULL WHERE operation_id = %s', self::table_name(), $operation_id));
            self::close_claim($operation_id);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ([] === $ids) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; one %d per id, all bound on this line.
        $wpdb->query((string) $wpdb->prepare('UPDATE %i SET undo_claim = NULL WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')', array_merge([ self::table_name() ], $ids)));
        self::close_claim(self::claim_key($ids));
    }

    /**
     * Release every claim whose undo ended before it finished: a fatal
     * error, the PHP time limit, a killed process, a lost connection
     * (wordpress-mcp#1931). Without this its rows would read as undone
     * although nothing, or only part, was restored.
     *
     * An open claim carries a token, and the request that made it holds the
     * MySQL named lock of that token, which goes with its connection
     * however the request ends. So a token whose lock is free has no undo
     * running behind it, and one still running is never taken over. Any
     * doubt (the lock state cannot be read) leaves the claim alone. The
     * undo that follows makes its usual conflict check, so an object the
     * earlier undo partly restored is refused as changed, not overwritten.
     *
     * @return int How many ledger rows are available again.
     * @api pro
     */
    public static function release_interrupted(): int
    {
        $wpdb = self::db();
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; open claims must be read live.
        $tokens   = $wpdb->get_col((string) $wpdb->prepare('SELECT DISTINCT undo_claim FROM %i WHERE undo_claim IS NOT NULL', self::table_name()));
        $released = 0;
        foreach ($tokens as $token) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock state; no API exists.
            if (! is_string($token) || '1' !== (string) $wpdb->get_var((string) $wpdb->prepare('SELECT IS_FREE_LOCK(%s)', self::claim_lock($token)))) {
                continue;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger.
            $released += (int) $wpdb->query((string) $wpdb->prepare('UPDATE %i SET rolled_back_at = NULL, undo_claim = NULL WHERE undo_claim = %s', self::table_name(), $token));
        }
        $wpdb->suppress_errors($suppressed);

        return $released;
    }

    /**
     * Undo points still usable, newer than ledger row $after, that were
     * recorded before the first version that fingerprints their kind of
     * object, so their undo cannot see a later edit (wpmcp-pro#1134).
     *
     * @return array{count: int, newest: int}
     * @api pro
     */
    public static function unchecked_undo_points(int $after = 0): array
    {
        $upto = get_option(self::CHECKED_SINCE_OPTION, false);
        if (! is_numeric($upto) || (int) $upto <= $after) {
            return [ 'count' => 0, 'newest' => 0 ];
        }
        $wpdb  = self::db();
        $types = Conflict_State::TYPES;
        $in = implode(', ', array_fill(0, count($types), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; $in is a list of %s placeholders, all bound on this line.
        $row = $wpdb->get_row((string) $wpdb->prepare("SELECT COUNT(DISTINCT operation_id) AS points, MAX(id) AS newest FROM %i WHERE after_hash IS NULL AND rolled_back_at IS NULL AND id > %d AND id <= %d AND object_type IN ({$in})", array_merge([ self::table_name(), $after, (int) $upto ], $types)), ARRAY_A);
        $row = is_array($row) ? $row : [];

        return [
            'count'  => is_numeric($row['points'] ?? null) ? (int) $row['points'] : 0,
            'newest' => is_numeric($row['newest'] ?? null) ? (int) $row['newest'] : 0,
        ];
    }

    /** @var array<string, string> Open claims of this request: claim key => token. */
    private static array $claims = [];

    /** @param int[] $ids Unique row ids. */
    private static function claim_key(array $ids): string
    {
        sort($ids);
        return 'rows:' . implode(',', $ids);
    }

    private static function claim_lock(string $token): string
    {
        return 'wpmcp_undo_' . $token;
    }

    /**
     * Take the named lock of a new claim before it is written, so a visible
     * token always has a live lock behind it. Returns the token, or '' when
     * the server grants no lock: the claim is then written without one, and
     * reads as undone from the start, as before wordpress-mcp#1931.
     */
    private static function open_claim(string $key): string
    {
        $wpdb = self::db();
        $token = wp_generate_uuid4();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock; no API exists.
        if ('1' !== (string) $wpdb->get_var((string) $wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::claim_lock($token)))) {
            return '';
        }
        self::$claims[ $key ] = $token;

        return $token;
    }

    private static function close_claim(string $key): void
    {
        $wpdb = self::db();
        if (! isset(self::$claims[ $key ])) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock; no API exists.
        $wpdb->query((string) $wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::claim_lock(self::$claims[ $key ])));
        unset(self::$claims[ $key ]);
    }

    /**
     * The row count a claim query affected.
     *
     * @param int|bool $affected What $wpdb->query() returned.
     * @throws Mutation_Failed When the claim query failed.
     */
    private static function claimed($affected): int
    {
        $wpdb = self::db();
        if (false === $affected) {
            throw new Mutation_Failed(
                'Nothing was restored: the undo could not be recorded in the snapshot history'
                    . ($wpdb->last_error ? ' (' . esc_html($wpdb->last_error) . ')' : '')
                    . ', and an unrecorded undo could be applied a second time.'
            );
        }
        return (int) $affected;
    }

    private static function db(): \wpdb
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }

        return $db;
    }

    /**
     * The user who started a session: the user_id recorded on its first
     * undo point (issue #450). Every undo point has recorded the user who
     * wrote it since the table was created, so this needs no migration. 0
     * when that point was written with no user (cron, WP-CLI without
     * --user), and null when the session has no undo points left.
     * @api pro
     */
    public static function session_owner(string $session_id): ?int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; ownership must be read live.
        $owner = $wpdb->get_var($wpdb->prepare('SELECT user_id FROM %i WHERE session_id = %s ORDER BY id ASC LIMIT 1', self::table_name(), $session_id));
        return null === $owner ? null : (int) $owner;
    }

    /**
     * The owner of a named session the current user did not start and may
     * not act on as a whole: another user's id, or 0 for a session written
     * with no user. Null when the caller may act on it: it is the shared
     * catch-all, it has no undo points yet, it is theirs, they may manage
     * the site, or no user is acting (cron, WP-CLI without --user, a tool
     * undoing its own run). Rollback_Service refuses rolling such a session
     * back and save() refuses writing into it, so a caller adds to exactly
     * the named sessions they could roll back (issues #450 and #461).
     * @api pro
     */
    public static function foreign_session_owner(string $session_id): ?int
    {
        $user = get_current_user_id();
        if (0 === $user || self::is_loose_session($session_id) || current_user_can('manage_options')) {
            return null;
        }
        $owner = self::session_owner($session_id);
        return null === $owner || $owner === $user ? null : $owner;
    }

    /**
     * Why the current user may not write into a session, or null when they
     * may (foreign_session_owner()). Otherwise the owner's rollback-session
     * would also undo the other caller's writes. The refusal has its own
     * code, session_not_owned (issue #1267), the session in its data, and
     * the issue #627 contract (object_denied: the caller retries without
     * that session_id). A session written with no user gets the same code
     * with its own message.
     * @api pro
     */
    public static function session_write_refusal(string $session_id): ?\WP_Error
    {
        $owner = self::foreign_session_owner($session_id);
        if (null === $owner) {
            return null;
        }
        $message = self::session_refusal_message($owner, $session_id);
        $contract = new \WPMCP\MCP\Unavailable(
            'object_denied',
            '',
            'Leave session_id out or pass a new one, or ask the owner of the session or a site administrator to make the change.',
            [ 'who' => 'user' ]
        );

        return $contract->attach(new \WP_Error(self::SESSION_NOT_OWNED, $message, [ 'status' => 403, 'session_id' => $session_id ]));
    }

    /**
     * The refusal message of session_write_refusal() as a string, or null
     * when the current user may write into the session. Kept for callers
     * outside this plugin's free code: WPMCP Pro (Woo_Write) calls it, and
     * a site may run a Pro build older than this free code.
     * @api pro
     */
    public static function session_write_denial(string $session_id): ?string
    {
        $owner = self::foreign_session_owner($session_id);
        return null === $owner ? null : self::session_refusal_message($owner, esc_html($session_id));
    }

    /**
     * The text of a session refusal: $owner is the foreign owner's user id,
     * 0 when the session was written with no user.
     */
    private static function session_refusal_message(int $owner, string $session_id): string
    {
        return sprintf(
            0 === $owner
                ? 'Session "%s" has no recorded owner (it was written outside any user account), so only a site administrator can add changes to it. The change was not made: leave session_id out or pass a new one.'
                : 'Session "%s" was started by another user, so only they or a site administrator can add changes to it. The change was not made: leave session_id out or pass a new one.',
            $session_id
        );
    }

    /**
     * A write into a session the current user may not add to, refused
     * before anything is written (issue #1267). The thrown refusal is a
     * Mutation_Failed, so callers that undo on one still do; the Registrar
     * returns the carried WP_Error.
     *
     * @throws Post_Write_Refused When the session belongs to another user or to no user.
     * @api pro
     */
    public static function assert_session_writable(string $session_id): void
    {
        $refusal = self::session_write_refusal($session_id);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }
    }

    /**
     * The args hash of each named operation (issue #1126): rows of one call
     * share it, so the Audit Log can show the call as one row.
     *
     * @param string[] $operation_ids
     * @return array<string, string> operation_id => args_hash
     * @api pro
     */
    public static function args_hashes(array $operation_ids): array
    {
        global $wpdb;
        $operation_ids = array_values(array_unique(array_map('strval', $operation_ids)));
        if ([] === $operation_ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($operation_ids), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- this plugin's own table; $marks is a list of %s placeholders, all bound here.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT operation_id, args_hash FROM %i WHERE operation_id IN ({$marks})", array_merge([self::table_name()], $operation_ids)), ARRAY_A);
        $out  = [];
        foreach ((array) $rows as $row) {
            $out[ (string) $row['operation_id'] ] = (string) $row['args_hash'];
        }
        return $out;
    }

    /**
     * Distinct tool names and user ids in the history, for the Audit Log's
     * filter dropdowns (issue #1126).
     *
     * @return array{tools: string[], users: int[]}
     * @api pro
     */
    public static function filter_values(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table.
        $tools = (array) $wpdb->get_col($wpdb->prepare('SELECT DISTINCT tool_name FROM %i ORDER BY tool_name', self::table_name()));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table.
        $users = (array) $wpdb->get_col($wpdb->prepare('SELECT DISTINCT user_id FROM %i ORDER BY user_id', self::table_name()));
        $tools = array_values(array_unique(array_map(static fn ($t): string => self::short_tool_name((string) $t), $tools)));
        sort($tools);
        return [ 'tools' => $tools, 'users' => array_map('intval', $users) ];
    }

    /**
     * How many of a session's undo points are not undone yet, without
     * reading their before-images (the Audit Log's Undo session button,
     * issue #1150).
     * @api pro
     */
    public static function live_count_for_session(string $session_id): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; undo state must never be stale.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(DISTINCT operation_id) FROM %i WHERE session_id = %s AND rolled_back_at IS NULL', self::table_name(), $session_id));
    }

    /** @api pro */
    public static function list_by_session(string $session_id): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; reads back undo state that must never be stale.
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE session_id = %s ORDER BY id DESC', self::table_name(), $session_id), ARRAY_A);
    }

    /** @api pro */
    public static function recent(int $limit): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; reads back undo state that must never be stale.
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::table_name(), $limit), ARRAY_A);
    }

    /**
     * Ledger columns that identify a row without dragging its before-image
     * along. before_blob is a LONGBLOB holding a whole serialized object, so
     * a consumer that only needs to know WHICH objects were touched (the
     * change-set builder, issue #192) must never SELECT *: on a Pro history
     * limit of PHP_INT_MAX that is an unbounded read straight into PHP
     * memory. Callers that need the before-image fetch it per row via
     * get_by_operation().
     */
    private const INDEX_COLUMNS = 'id, operation_id, session_id, object_type, object_id, tool_name, created_at';

    /**
     * Identify (do not load) the rows of one session, newest first.
     *
     * @return array[] At most $limit rows, before_blob excluded.
     * @api pro
     */
    public static function index_by_session(string $session_id, int $limit): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; a session index must reflect the live rows.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- INDEX_COLUMNS is the literal column list declared on this class; the table is bound with %i and the values with %s/%d.
            'SELECT ' . self::INDEX_COLUMNS . ' FROM %i WHERE session_id = %s ORDER BY id DESC LIMIT %d',
            self::table_name(),
            $session_id,
            $limit
        ), ARRAY_A);
    }

    /**
     * Identify (do not load) the rows written after a ledger row id, newest
     * first. Strictly greater than: the marker row is the caller's "I have
     * already seen this" cursor.
     *
     * @return array[] At most $limit rows, before_blob excluded.
     * @api pro
     */
    public static function index_since(int $since_id, int $limit): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; a since-marker index must reflect the live rows.
        return (array) $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- INDEX_COLUMNS is the literal column list declared on this class; the table is bound with %i and the values with %d.
            'SELECT ' . self::INDEX_COLUMNS . ' FROM %i WHERE id > %d ORDER BY id DESC LIMIT %d',
            self::table_name(),
            $since_id,
            $limit
        ), ARRAY_A);
    }

    /**
     * The lowest row id still in the ledger: the retention floor left behind
     * by prune(). A consumer deriving a set of "everything touched since X"
     * is only telling the truth if X is above this floor, so the floor has
     * to be readable. Null when the ledger is empty.
     * @api pro
     */
    public static function min_id(): ?int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the retention floor moves with every prune, so it must be read live.
        $min = $wpdb->get_var($wpdb->prepare('SELECT MIN(id) FROM %i', self::table_name()));
        return null === $min ? null : (int) $min;
    }

    /**
     * The next $limit rows after ledger row $after_id, oldest first, whole
     * (before_blob included): one page of a personal data export or erasure
     * (issue #478). Keyed on the row id rather than an offset so a prune
     * between two pages cannot shift a row past the cursor unread. Empty
     * when the table is not installed.
     *
     * @return array[]
     * @api pro
     */
    public static function page_after(int $after_id, int $limit): array
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; a privacy request must read the live rows, one bounded page at a time.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', self::table_name(), $after_id, max(1, $limit)), ARRAY_A);
        $wpdb->suppress_errors($suppressed);

        return is_array($rows) ? $rows : [];
    }

    /**
     * Rewrite one ledger row's before-image in place (issue #478: a
     * personal data erasure redacts it). Loud on failure, like save().
     *
     * @throws Mutation_Failed When the row could not be rewritten.
     * @api pro
     */
    public static function replace_snapshot(int $id, array $snapshot): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the redacted before-image must be written directly.
        $written = $wpdb->update(self::table_name(), [ 'before_blob' => Snapshot::serialize($snapshot) ], [ 'id' => $id ]);
        if (false === $written) {
            throw new Mutation_Failed(
                'The snapshot could not be rewritten'
                    . ($wpdb->last_error ? ' (' . esc_html($wpdb->last_error) . ')' : '') . '.'
            );
        }
    }

    /**
     * How many ledger rows record $user_id as the account that made the change.
     *
     * @api pro
     */
    public static function count_for_user(int $user_id): int
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the count must be live.
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id = %d', self::table_name(), $user_id));
        $wpdb->suppress_errors($suppressed);

        return null === $count ? 0 : (int) $count;
    }

    /**
     * How many rows are currently in the ledger; 0 when the table is not installed yet.
     *
     * @api pro
     */
    public static function row_count(): int
    {
        global $wpdb;
        $suppressed = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the row count must be live.
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::table_name()));
        $wpdb->suppress_errors($suppressed);

        return null === $count ? 0 : (int) $count;
    }

    /** The database space the undo history takes, in bytes, as the server reports it; 0 when it does not. */
    public static function storage_bytes(): int
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the size of this plugin's own ledger; the caller caches it.
        $bytes = $wpdb->get_var($wpdb->prepare('SELECT data_length + index_length FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name = %s', self::table_name()));

        return is_numeric($bytes) ? (int) $bytes : 0;
    }

    /**
     * Void the undo point of a mutation that did not happen. Safe_Mutation
     * persists the snapshot before it runs the closure, so a closure that
     * throws (a refused write, a concurrency check) leaves a row whose
     * captured state may predate a write that DID land in the meantime;
     * restoring it later would clobber that newer write. Callers that refuse
     * inside the closure remove the row with this rather than leave a
     * restorable operation that describes nothing.
     * @api pro
     */
    public static function delete_operation(string $operation_id): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; voiding one undo point is a direct row delete.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE operation_id = %s', self::table_name(), $operation_id));
    }

    /**
     * Resolve an operation_id to its ledger row id. operation_id is the
     * identifier every tool hands back to clients (list-operations, the
     * history screen); the numeric row id is not exposed anywhere, so a
     * marker API that only accepted the row id would be unreachable.
     * @api pro
     */
    public static function id_for_operation(string $operation_id): ?int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger; the operation_id to row id resolution must see the live rows.
        $id = $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE operation_id = %s',
            self::table_name(),
            $operation_id
        ));
        return null === $id ? null : (int) $id;
    }

    /**
     * Option holding session_id => number of that session's ledger rows that
     * prune() has discarded. The surviving ledger cannot answer "did this
     * session lose rows?" (prune deletes by id, sessions interleave, and a
     * session whose every row is gone leaves no trace at all), so the answer
     * is recorded at the one moment it is knowable: inside prune(), before
     * the DELETE. Read by the change-set builder (issue #192) to report a
     * session-derived change set as truncated only when it actually is.
     * @api pro
     */
    public const PRUNED_SESSIONS_OPTION = 'wpmcp_pruned_sessions';

    /**
     * Cap on remembered sessions. Entries are kept in insertion order and the
     * oldest are dropped past this, so the option stays a few KB no matter
     * how long the site lives. A session older than the last hundred pruned
     * ones has no surviving rows, and that it was pruned at all is still
     * answered by PRUNED_SESSION_FILTER_OPTION (see was_session_pruned()).
     */
    private const PRUNED_SESSIONS_MAX = 100;

    /**
     * How many of a session's ledger rows prune() has discarded (0 if none, or if the record has aged out).
     *
     * @api pro
     */
    public static function pruned_rows_for_session(string $session_id): int
    {
        $map = get_option(self::PRUNED_SESSIONS_OPTION, []);
        if (! is_array($map) || ! isset($map[ $session_id ])) {
            return 0;
        }
        return (int) $map[ $session_id ];
    }

    /**
     * Option holding a fixed-size Bloom filter of every named session prune()
     * has ever discarded rows from (issue #442).
     *
     * PRUNED_SESSIONS_OPTION keeps exact counts, but only for the newest
     * PRUNED_SESSIONS_MAX sessions, so a run dropped long ago fell out of it
     * and rollback-session then answered "0 restored" as if there had never
     * been anything to undo. This answers the one question that must outlive
     * that window, "was this session ever pruned?", in constant space: the
     * filter never grows, never forgets a session it has seen (no false
     * negatives), and its only error is the rare "maybe pruned" for an id
     * that was not. Callers consult it only for a session that has no rows
     * left, so a false positive can change which reason an empty rollback
     * gives, never refuse a session that still has undo points.
     * @api pro
     */
    public const PRUNED_SESSION_FILTER_OPTION = 'wpmcp_pruned_session_filter';

    /**
     * Filter size in bytes (65,536 bits, 16 KB stored as hex and not
     * autoloaded), with PRUNED_SESSION_FILTER_HASHES bit positions per
     * session. The false
     * positive rate stays under 1% for the first ~6,800 pruned named
     * sessions and rises slowly after; the catch-all session, where most
     * single writes land, is never added.
     */
    private const PRUNED_SESSION_FILTER_BYTES = 8192;

    private const PRUNED_SESSION_FILTER_HASHES = 4;

    /**
     * Whether prune() has ever discarded rows of this named session: exact
     * for the recent sessions, and for older ones answered by the filter.
     * @api pro
     */
    public static function was_session_pruned(string $session_id): bool
    {
        if ('' === $session_id || self::is_loose_session($session_id)) {
            return false;
        }
        if (self::pruned_rows_for_session($session_id) > 0) {
            return true;
        }
        $filter = self::pruned_session_filter();
        foreach (self::filter_bits($session_id) as $bit) {
            if (0 === (ord($filter[ $bit >> 3 ]) & (1 << ($bit & 7)))) {
                return false;
            }
        }
        return true;
    }

    /** The stored filter, or an empty one when absent or malformed. */
    private static function pruned_session_filter(): string
    {
        $stored = get_option(self::PRUNED_SESSION_FILTER_OPTION, '');
        $raw    = is_string($stored) && 2 * self::PRUNED_SESSION_FILTER_BYTES === strlen($stored) && ctype_xdigit($stored)
            ? hex2bin($stored)
            : false;
        if (! is_string($raw)) {
            return str_repeat("\0", self::PRUNED_SESSION_FILTER_BYTES);
        }
        return $raw;
    }

    /** @return int[] the filter bit positions of one session id */
    private static function filter_bits(string $session_id): array
    {
        $hash = hash('sha256', $session_id, true);
        $bits = [];
        for ($i = 0; $i < self::PRUNED_SESSION_FILTER_HASHES; $i++) {
            $bits[] = (ord($hash[ 2 * $i ]) << 8 | ord($hash[ 2 * $i + 1 ])) % (self::PRUNED_SESSION_FILTER_BYTES * 8);
        }
        return $bits;
    }

    /** @param string[] $session_ids */
    private static function add_to_pruned_session_filter(array $session_ids): void
    {
        $filter  = self::pruned_session_filter();
        $changed = false;
        foreach ($session_ids as $session_id) {
            $session_id = (string) $session_id;
            if ('' === $session_id || self::is_loose_session($session_id)) {
                continue;
            }
            foreach (self::filter_bits($session_id) as $bit) {
                $byte = ord($filter[ $bit >> 3 ]);
                $mask = 1 << ($bit & 7);
                if (0 === ($byte & $mask)) {
                    $filter[ $bit >> 3 ] = chr($byte | $mask);
                    $changed             = true;
                }
            }
        }
        if ($changed) {
            update_option(self::PRUNED_SESSION_FILTER_OPTION, bin2hex($filter), false);
        }
    }

    /**
     * After undo points were deleted by age: a session with none left keeps
     * only its mark in the filter, which still explains an empty rollback. Its
     * exact count goes, since a connection that comes back writes under the
     * same session id, and those new undo points must stay usable. A session
     * with some left keeps its count, less what is left.
     *
     * @param non-empty-list<string> $session_ids
     */
    public static function settle_pruned_sessions(array $session_ids): void
    {
        $map = get_option(self::PRUNED_SESSIONS_OPTION, []);
        if (! is_array($map)) {
            return;
        }
        $wpdb = self::db();
        $left = [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own ledger; one %s per session, all bound on this line.
        $rows = $wpdb->get_results((string) $wpdb->prepare('SELECT session_id, COUNT(*) AS n FROM %i WHERE session_id IN (' . implode(', ', array_fill(0, count($session_ids), '%s')) . ') GROUP BY session_id', array_merge([ self::table_name() ], $session_ids)), ARRAY_A);
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_string($row['session_id'] ?? null) && is_numeric($row['n'] ?? null)) {
                $left[ $row['session_id'] ] = (int) $row['n'];
            }
        }
        foreach ($session_ids as $session_id) {
            $count = is_numeric($map[ $session_id ] ?? null) ? (int) $map[ $session_id ] : 0;
            if (isset($left[ $session_id ]) && $count > $left[ $session_id ]) {
                $map[ $session_id ] = $count - $left[ $session_id ];
            } else {
                unset($map[ $session_id ]);
            }
        }
        update_option(self::PRUNED_SESSIONS_OPTION, $map, false);
    }

    /**
     * A session whose undo points were all pruned writes again (a connection
     * that was idle for a while): its record starts again with this first
     * undo point (wpmcp-pro#1178). With the old count kept, its undo was
     * refused for good and prune() took its new undo points before older
     * ones. The filter still knows it was pruned, so an undo can say that
     * the earlier changes stay. A session with some of its rows left keeps
     * its count: undoing what is left would be undoing part of it.
     */
    private static function restart_pruned_session(string $session_id, int $new_row): void
    {
        if (self::is_loose_session($session_id) || 0 === self::pruned_rows_for_session($session_id)) {
            return;
        }
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own ledger.
        $left = $db->get_var((string) $db->prepare('SELECT id FROM %i WHERE session_id = %s AND id <> %d LIMIT 1', self::table_name(), $session_id, $new_row));
        if (null !== $left || '' !== $db->last_error) {
            return;
        }
        $map = get_option(self::PRUNED_SESSIONS_OPTION, []);
        if (! is_array($map)) {
            return;
        }
        unset($map[ $session_id ]);
        update_option(self::PRUNED_SESSIONS_OPTION, $map, false);
    }

    /** @param array<array-key, int> $counts session_id => rows about to be deleted */
    public static function record_pruned_sessions(array $counts): void
    {
        if ([] === $counts) {
            return;
        }
        $map = get_option(self::PRUNED_SESSIONS_OPTION, []);
        if (! is_array($map)) {
            $map = [];
        }
        foreach ($counts as $session_id => $count) {
            $session_id = (string) $session_id;
            if ('' === $session_id) {
                continue;
            }
            // Re-touching a key keeps its original position, so a long-running
            // session can still age out behind newer ones.
            $map[ $session_id ] = (int) ($map[ $session_id ] ?? 0) + (int) $count;
        }
        if (count($map) > self::PRUNED_SESSIONS_MAX) {
            $map = array_slice($map, -self::PRUNED_SESSIONS_MAX, null, true);
        }
        update_option(self::PRUNED_SESSIONS_OPTION, $map, false);
        self::add_to_pruned_session_filter(array_map('strval', array_keys($counts)));
    }

    /**
     * How many snapshots a site keeps. One number for every install: no
     * licence, no tier, nothing a payment changes. Filterable so a site
     * that wants deeper history can have it for free, which is the
     * difference guideline 5 draws between a product decision and a lock.
     * @api pro
     */
    public static function history_limit(): int
    {
        $raw = apply_filters('wpmcp_snapshot_history_limit', self::DEFAULT_HISTORY_LIMIT);

        // Validated before the cast, not after. `(int) [20]` is 1, which
        // would prune the table to a single row and delete every other
        // operation's file backups; a float past PHP_INT_MAX emits a warning
        // mid-write and yields garbage. Anything that is not a plain number
        // in range is a filter bug, so the constant answers instead.
        if (! is_numeric($raw) || $raw < 1 || $raw > PHP_INT_MAX) {
            return self::DEFAULT_HISTORY_LIMIT;
        }

        return (int) $raw;
    }

    /**
     * The retention depth an upgrading install arrives with, or 0.
     *
     * Flattening the cap (issue #158) turned an unlimited 0.8.0 Pro history
     * into a 20-row one, and prune() deletes the File_Backup bytes behind
     * every row it drops. Doing that on the first write after an unattended
     * update is a decision the site owner never made, so the depth the table
     * already had is recorded once and held as a floor until the owner makes
     * it: either by setting the filter, or by acknowledging the admin notice
     * (Snapshot_Retention_Notice). The floor is a frozen number, so it holds
     * the existing history without letting the table grow further.
     * @api pro
     */
    public static function ensure_retention_floor(): int
    {
        $stored = get_option(self::HISTORY_FLOOR_OPTION, false);
        if (false !== $stored) {
            return max(0, (int) $stored);
        }

        $existing = self::row_count();
        $floor    = $existing > self::DEFAULT_HISTORY_LIMIT ? $existing : 0;
        add_option(self::HISTORY_FLOOR_OPTION, $floor, '', true);

        return $floor;
    }

    /**
     * Whether an upgraded install is still holding its pre-cap history.
     *
     * @api pro
     */
    public static function has_retention_floor(): bool
    {
        return self::ensure_retention_floor() > 0 && ! has_filter('wpmcp_snapshot_history_limit');
    }

    /**
     * Hold history at $depth until the owner decides, the same way an
     * upgraded install is held. For a caller that is about to lower the cap
     * on its own (a lapsed licence), so the drop is the owner's choice and
     * not a side effect of the next write. A depth at or under the cap has
     * nothing to protect.
     * @api pro
     */
    public static function hold_retention_floor(int $depth): void
    {
        if ($depth > self::DEFAULT_HISTORY_LIMIT) {
            update_option(self::HISTORY_FLOOR_OPTION, $depth, true);
        }
    }

    /**
     * The owner has decided: pruning may proceed down to the cap.
     *
     * @api pro
     */
    public static function acknowledge_retention_floor(): void
    {
        update_option(self::HISTORY_FLOOR_OPTION, 0, true);
    }

    /**
     * Sessions that are not a run: the catch-all a tool writes to when the
     * caller names no session. Their rows are ordinary single writes and are
     * pruned one by one, exactly as the flat cap always did.
     */
    public const LOOSE_SESSIONS = [ '', 'default' ];

    /**
     * Whether a session id is the catch-all rather than one named run.
     *
     * @api pro
     */
    public static function is_loose_session(string $session_id): bool
    {
        return in_array($session_id, self::LOOSE_SESSIONS, true);
    }

    /**
     * Prune the history back to $keep rows, by whole sessions (issue #439).
     *
     * A bulk run (an optimize-media background run, a product import, a
     * database cleanup continued over many calls, mirror restores under one
     * session_id) writes one undo point per item under one session, and
     * rollback-session promises to undo the whole run. Deleting the oldest
     * rows by id cut such a run down to the cap, and the rollback then
     * restored only part of it without saying so. So:
     *
     * - Rows of the catch-all session ('default', or none) are ordinary
     *   single writes: each is its own unit, pruned oldest first to the cap.
     * - A linked undo group in the catch-all session is one unit
     *   (wpmcp-pro#915): a global class delete and the page undo points it
     *   links (wpmcp-pro#494), and the two halves of a theme switch (issue
     *   #869). rollback-operation undoes such a group as one undo, so a cut
     *   one restored the class without its pages, or one theme option
     *   without the other. See linked_groups().
     * - A named session is one unit, kept or dropped whole, never cut.
     *   A run-plan run (its session is the plan run id, MCP\Plan_Context)
     *   counts as ONE entry toward $keep however many writes it made
     *   (wordpress-mcp#1134, owner decision): the person sees one action
     *   with one undo. Every other unit counts its rows.
     * - Units are ranked by their newest row. Walking from the newest, each
     *   unit is kept while the rows kept so far plus its own stay within
     *   $keep; the first that does not fit, and every older unit, is dropped.
     * - Two units are always kept, whatever their size: the newest named
     *   session (the run being written, or the one that just finished), and
     *   the newest unit larger than $keep (the last bulk run, or the last
     *   linked group larger than the cap: a class delete on more pages than
     *   the cap). Both count toward $keep, so ordinary history newer than
     *   them still fits the cap.
     *
     * The upper bound: $keep rows of recent history, plus at most those two
     * whole units. A run or a group stays undoable until a newer one larger
     * than the cap is written and a later write prunes; then it is dropped
     * whole. A
     * dropped session is recorded (PRUNED_SESSIONS_OPTION, and for good in
     * PRUNED_SESSION_FILTER_OPTION) before any of its rows go, so
     * rollback-session refuses it instead of undoing part of it or reporting
     * nothing to undo, and a session larger than one batch is finished by
     * the next prunes.
     *
     * At most PRUNE_BATCH_LIMIT rows go per call (plus the rest of a linked
     * group the batch reached into, so no call leaves one cut), never below
     * the retention floor an upgrading install arrived with. $keep defaults to
     * history_limit(), so a call site cannot forget the cap. Each pruned
     * row's attachment file backup dir (if any) is deleted too, via
     * File_Backup::delete_backup_dir(), so a force-deleted attachment's
     * backed-up bytes do not accumulate once its snapshot can no longer be
     * rolled back to; that call is a no-op for rows that never had one.
     * @api pro
     */
    public static function prune(?int $keep = null): int
    {
        if (self::$prune_holds > 0) {
            return 0;
        }
        /**
         * Whether a multi-request operation still running needs every undo
         * point it has written so far (issue #432: a background
         * optimize-media run spans many cron requests, and a write between
         * two of them would otherwise prune its first ones). The next write
         * once nothing holds prunes to the cap as usual.
         *
         * @param bool $held
         */
        if (true === apply_filters('wpmcp_snapshot_prune_held', false)) {
            return 0;
        }

        $keep = $keep ?? self::history_limit();

        // A filter is the owner deciding what the depth should be, which is
        // exactly what the floor was holding the question open for.
        if (self::ensure_retention_floor() > 0) {
            if (has_filter('wpmcp_snapshot_history_limit')) {
                self::acknowledge_retention_floor();
            } else {
                $keep = max($keep, self::ensure_retention_floor());
            }
        }
        $keep = max(1, $keep);

        if (self::row_count() <= $keep) {
            return 0;
        }

        return self::delete_planned(self::plan_prune($keep));
    }

    /**
     * Snapshot object type of a global class write (wpmcp-pro#494), and the
     * data key listing the page undo points it links. The same strings as
     * Global_Classes_Store::SNAPSHOT_TYPE and ::LINKED_KEY: the safety core
     * never names an Elementor tool class, since not every release flavor
     * ships one (the flavor class guard).
     */
    public const LINKED_GROUP_TYPE = 'elementor_global_classes';
    public const LINKED_GROUP_KEY  = 'linked_operations';

    /**
     * The object types whose undo point can head a linked group: a global
     * class write, and the first post of a link-post-translations call,
     * which links the undo points of the other posts it moved
     * (wpmcp-pro#1180). Post rows are many, so those heads are looked for
     * by the tool that writes them.
     */
    public const LINKED_GROUP_TYPES = [ self::LINKED_GROUP_TYPE, 'post' ];
    public const LINKED_GROUP_TOOL  = 'link-post-translations';

    /**
     * Decide what prune() drops.
     *
     * @return array{sessions: string[], loose_below: int, loose_kept: int[], loose_groups: array<int, array<int, int>>}
     *         the named sessions to drop, oldest first and only as many as
     *         one batch can reach; the row id below which catch-all rows go
     *         (PHP_INT_MAX when none is kept); the rows of kept linked
     *         groups below it, which stay; and the dropped linked groups,
     *         which a batch takes whole
     */
    private static function plan_prune(int $keep): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $t     = self::table_name();
        $loose = self::LOOSE_SESSIONS;

        /** @var array<int, array<string, string>> $sessions */
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; pruning must see the live row set.
        $sessions = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT session_id, COUNT(*) AS n, MAX(id) AS last FROM %i WHERE session_id NOT IN (%s, %s) GROUP BY session_id',
            $t,
            $loose[0],
            $loose[1]
        ), ARRAY_A);

        // Only the newest $keep catch-all rows can fit; every older one is
        // dropped whatever else the walk decides, unless it belongs to a
        // linked group that is kept.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; pruning must see the live row set.
        $loose_ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            'SELECT id FROM %i WHERE session_id IN (%s, %s) ORDER BY id DESC LIMIT %d',
            $t,
            $loose[0],
            $loose[1],
            $keep
        )));

        $units   = [];
        $newest  = null;
        foreach ($sessions as $row) {
            $name = $row['session_id'] ?? '';
            $rows = (int) ($row['n'] ?? 0);
            // A run-plan run is one entry, however many writes it made
            // (wordpress-mcp#1134): it weighs 1 against the cap.
            $unit = [ 'last' => (int) ($row['last'] ?? 0), 'n' => $rows, 'w' => \WPMCP\MCP\Plan_Context::is_run($name) ? 1 : $rows, 'session' => $name, 'ids' => [] ];
            $units[] = $unit;
            if (null === $newest || $unit['last'] > $newest['last']) {
                $newest = $unit;
            }
        }
        $grouped = [];
        foreach (self::linked_groups([] === $loose_ids ? PHP_INT_MAX : min($loose_ids)) as $ids) {
            $units[] = [ 'last' => max($ids), 'n' => count($ids), 'w' => count($ids), 'session' => null, 'ids' => $ids ];
            foreach ($ids as $id) {
                $grouped[ $id ] = true;
            }
        }
        foreach ($loose_ids as $id) {
            if (! isset($grouped[ $id ])) {
                $units[] = [ 'last' => $id, 'n' => 1, 'w' => 1, 'session' => null, 'ids' => [] ];
            }
        }
        usort($units, static fn (array $a, array $b): int => $b['last'] <=> $a['last']);

        // The newest unit larger than $keep: the last bulk run, or the last
        // linked group larger than the cap.
        $bulk = null;
        foreach ($units as $unit) {
            if ($unit['w'] > $keep) {
                $bulk = $unit;
                break;
            }
        }
        $always_kept = static fn (array $unit): bool => (null !== $unit['session'] && $unit['session'] === ($newest['session'] ?? null))
            || (null !== $bulk && $unit['last'] === $bulk['last']);

        $kept_rows   = 0;
        $full        = false;
        $oldest_kept = null;
        $dropped     = [];
        $spared      = [];
        $groups_out  = [];
        foreach ($units as $unit) {
            $session = $unit['session'];
            if ($always_kept($unit)) {
                $kept_rows += $unit['w'];
                array_push($spared, ...$unit['ids']);
                continue;
            }
            // Already partly deleted (a drop larger than one batch, or a
            // flat prune before this one): the rest goes too.
            $doomed = null !== $session && self::pruned_rows_for_session($session) > 0;
            if (! $doomed && ! $full && $kept_rows + $unit['w'] <= $keep) {
                $kept_rows += $unit['w'];
                if (null === $session) {
                    $oldest_kept = $unit['last'];
                    array_push($spared, ...$unit['ids']);
                }
                continue;
            }
            if (! $doomed) {
                $full = true;
            }
            if (null !== $session) {
                $dropped[] = $unit;
            } elseif ([] !== $unit['ids']) {
                $groups_out[] = $unit['ids'];
            }
        }

        // Oldest first, and only as many sessions as one batch can reach, so
        // the IN list stays bounded however many sessions a site has.
        $dropped = array_reverse($dropped);
        $names   = [];
        $reach   = 0;
        foreach ($dropped as $unit) {
            if ($reach >= self::PRUNE_BATCH_LIMIT) {
                break;
            }
            $names[] = (string) $unit['session'];
            $reach  += $unit['n'];
        }

        // Kept catch-all units are always the newest ones (the walk keeps
        // them only until the first unit that does not fit), so every
        // catch-all row from the oldest kept unit's newest row up is kept,
        // and below it everything goes but the rows of a kept linked group
        // (its older rows can sit below a dropped single write).
        $below = $oldest_kept ?? PHP_INT_MAX;

        return [
            'sessions'     => $names,
            'loose_below'  => $below,
            'loose_kept'   => array_values(array_filter($spared, static fn (int $id): bool => $id < $below)),
            'loose_groups' => $groups_out,
        ];
    }

    /**
     * Delete one batch of what plan_prune() dropped, oldest rows first, and
     * record per session what went before anything is deleted.
     *
     * @param array{sessions: string[], loose_below: int, loose_kept: int[], loose_groups: array<int, array<int, int>>} $plan
     */
    private static function delete_planned(array $plan): int
    {
        global $wpdb;
        $t     = self::table_name();
        $loose = self::LOOSE_SESSIONS;

        $sessions = $plan['sessions'];
        $kept     = $plan['loose_kept'];
        $values   = [ $t ];
        array_push($values, ...$sessions);
        array_push($values, $loose[0], $loose[1], $plan['loose_below']);
        array_push($values, ...$kept);
        $values[] = self::PRUNE_BATCH_LIMIT;

        // The planned sessions, when there are any, OR the loose rows below
        // the oldest kept one but those of a kept linked group: literal
        // fragments and placeholders only, one %s per session and one %d per
        // kept row (issue #1147).
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own table; every value is bound through the spread.
        /** @var array<int, array<string, string>> $batch */
        $batch = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, operation_id, session_id FROM %i WHERE '
                . ([] !== $sessions ? 'session_id IN (' . implode(', ', array_fill(0, count($sessions), '%s')) . ') OR ' : '')
                . '(session_id IN (%s, %s) AND id < %d'
                . ([] !== $kept ? ' AND id NOT IN (' . implode(', ', array_fill(0, count($kept), '%d')) . ')' : '')
                . ') ORDER BY id ASC LIMIT %d',
            ...$values
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        if ([] === $batch) {
            return 0;
        }
        $batch = self::finish_groups($batch, $plan['loose_groups']);

        $ids         = [];
        $per_session = [];
        foreach ($batch as $row) {
            $ids[]      = (int) $row['id'];
            $session_id = (string) $row['session_id'];
            $per_session[ $session_id ] = ($per_session[ $session_id ] ?? 0) + 1;
        }

        // Recorded before the delete: a session is not undoable from the
        // moment its first row is about to go.
        self::record_pruned_sessions($per_session);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own table; the id list is one %d placeholder per id, bound through the spread.
        $deleted = (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE id IN (' . implode(', ', array_fill(0, count($ids), '%d')) . ')',
            $t,
            ...$ids
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        foreach ($batch as $row) {
            File_Backup::delete_backup_dir((string) $row['operation_id']);
        }

        return $deleted;
    }

    /**
     * A batch that reached into a dropped linked group takes the rest of it
     * (wpmcp-pro#915): the batch ends at PRUNE_BATCH_LIMIT rows by id, and a
     * group cut there would leave a class row without some of its pages
     * until the next write. A group is at most one class delete's pages
     * plus its class row, so this exceeds the batch by less than one group.
     *
     * @param array<int, array<string, string>> $batch
     * @param array<int, array<int, int>>       $groups
     * @return array<int, array<string, string>>
     */
    private static function finish_groups(array $batch, array $groups): array
    {
        if ([] === $groups) {
            return $batch;
        }
        $in = [];
        foreach ($batch as $row) {
            $in[ (int) ($row['id'] ?? 0) ] = true;
        }
        $missing = [];
        foreach ($groups as $ids) {
            if ([] !== array_intersect_key(array_flip($ids), $in)) {
                foreach ($ids as $id) {
                    if (! isset($in[ $id ])) {
                        $missing[] = $id;
                    }
                }
            }
        }
        if ([] === $missing) {
            return $batch;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own table; one %d placeholder per id, bound through the spread.
        /** @var array<int, array<string, string>> $rest */
        $rest = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, operation_id, session_id FROM %i WHERE id IN (' . implode(', ', array_fill(0, count($missing), '%d')) . ')',
            self::table_name(),
            ...$missing
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        return array_merge($batch, $rest);
    }

    /**
     * The operations a stored undo point links into one undo group: the page
     * undo points of a global class write, the other posts of a link of
     * translations, or the other half of a theme
     * switch. None for any other row, or one that cannot be read.
     *
     * @return list<string>
     */
    public static function linked_operation_ids(string $blob): array
    {
        try {
            $snapshot = Snapshot::unserialize($blob);
        } catch (\RuntimeException $e) {
            return [];
        }
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $ids  = [ Theme_Switch_Snapshot::partner_id($snapshot) ];
        if (in_array($snapshot['object_type'] ?? null, self::LINKED_GROUP_TYPES, true)) {
            $ids = is_array($data[ self::LINKED_GROUP_KEY ] ?? null) ? $data[ self::LINKED_GROUP_KEY ] : [];
        }

        return array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && '' !== $id));
    }

    /**
     * The linked undo groups among the catch-all rows (wpmcp-pro#915), each
     * as its live row ids, two or more. A global class write's row lists
     * its page undo points (saved before it, so it is the group's newest
     * row); each half of a theme switch names the other. Class rows are
     * found anywhere by their object type, so the newest group larger than
     * the cap is known wherever it sits. Theme option rows are only read
     * from $from up (the newest catch-all rows the walk can keep): a pair
     * wholly older than those is dropped whole by the cut below the oldest
     * kept row anyway. A row that cannot be read is no group, only itself.
     *
     * @return list<non-empty-list<int>>
     */
    private static function linked_groups(int $from): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $t     = self::table_name();
        $loose = self::LOOSE_SESSIONS;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpmcp_snapshots is this plugin's own table; pruning must see the live row set.
        /** @var array<int, array<string, string>> $heads */
        $heads = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, before_blob FROM %i WHERE session_id IN (%s, %s) AND (object_type = %s OR tool_name = %s OR (object_type = %s AND id >= %d))',
            $t,
            $loose[0],
            $loose[1],
            self::LINKED_GROUP_TYPE,
            self::LINKED_GROUP_TOOL,
            'option',
            $from
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        /** @var array<int, list<string>> $links */
        $links = [];
        foreach ($heads as $head) {
            $ids = self::linked_operation_ids($head['before_blob'] ?? '');
            if ([] !== $ids) {
                $links[ (int) ($head['id'] ?? 0) ] = $ids;
            }
        }
        if ([] === $links) {
            return [];
        }

        $wanted = array_values(array_unique(array_merge(...array_values($links))));
        $values = [ $t, $loose[0], $loose[1] ];
        array_push($values, ...$wanted);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- wpmcp_snapshots is this plugin's own table; one %s per operation id, bound through the spread.
        /** @var array<int, array<string, string>> $found */
        $found = (array) $wpdb->get_results($wpdb->prepare(
            'SELECT id, operation_id FROM %i WHERE session_id IN (%s, %s) AND operation_id IN (' . implode(', ', array_fill(0, count($wanted), '%s')) . ')',
            ...$values
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $row_of = [];
        foreach ($found as $row) {
            $row_of[ $row['operation_id'] ?? '' ] = (int) ($row['id'] ?? 0);
        }

        // Union the links: the two halves of a theme switch each name the
        // other, so both land in one group.
        /** @var array<int, int> $root */
        $root = [];
        $find = static function (int $id) use (&$root): int {
            while (isset($root[ $id ]) && $root[ $id ] !== $id) {
                $id = $root[ $id ];
            }
            return $id;
        };
        foreach ($links as $head_id => $ids) {
            $root[ $head_id ] ??= $head_id;
            foreach ($ids as $operation_id) {
                if (! isset($row_of[ $operation_id ])) {
                    continue; // Gone already: the group is what is left of it.
                }
                $member          = $row_of[ $operation_id ];
                $root[ $member ] ??= $member;
                $root[ $find($member) ] = $find($head_id);
            }
        }
        /** @var array<int, list<int>> $by_root */
        $by_root = [];
        foreach (array_keys($root) as $id) {
            $by_root[ $find($id) ][] = $id;
        }
        $groups = [];
        foreach ($by_root as $ids) {
            if (count($ids) > 1) {
                $groups[] = $ids;
            }
        }

        return $groups;
    }
}
