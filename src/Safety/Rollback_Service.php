<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches brief's public interface).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches brief's public interface).

namespace WPMCP\Safety;

use WPMCP\Tools\WooCommerce\Wc_Mail_Hold;
use WPMCP\Privacy\Snapshot_Redactor;
use WPMCP\Tools\Content\Content_Guard;
use WPMCP\Tools\Database\Database_Guard;
use WPMCP\Tools\Builders\Avada_Cache;
use WPMCP\Tools\Builders\Beaver_Builder_Cache;
use WPMCP\Tools\Builders\BeTheme_Cache;
use WPMCP\Tools\Builders\Breakdance_Cache;
use WPMCP\Tools\Builders\Bricks_Cache;
use WPMCP\Tools\Builders\Builder_Design_Refresh;
use WPMCP\Tools\Builders\Oxygen_Classic_Cache;
use WPMCP\Tools\Builders\Elementor_Cache;

if (! defined('ABSPATH')) {
    exit;
}

/** @api pro */
class Rollback_Service
{
    /**
     * Non-fatal findings from the most recent restore, currently only ever
     * produced by the db_rows path's conflict detection (rows that changed,
     * vanished, or were reclaimed since the operation being undone). A
     * conflict is deliberately a WARNING, not a failure: rollback still
     * restores the captured before-image (that is the promise), but the
     * caller is told the ground shifted underneath it. Collected statically
     * because apply_snapshot() is a void pipeline shared by callers that
     * cannot thread a return value through (Safe_Mutation::restore).
     */
    private static array $warnings = [];

    /**
     * Set while an agent-facing rollback runs for a caller without
     * moderate_comments: the comments a post snapshot resurrects then come
     * back with the commenter's email, IP and user agent blank (issue #362).
     * Static for the same reason as $warnings: apply_snapshot() is a void
     * pipeline, and Safe_Mutation's own unwind must stay exact.
     */
    private static bool $blank_commenter_data = false;

    /**
     * Whether the most recent creation undo left a post it covers untouched
     * (issue #756; a build-page's page, wpmcp-pro#326), so the undo point
     * was not applied and stays live.
     */
    private static bool $creation_untouched = false;

    /** Deletes the files of undone imports; one for the whole undo, which shares its time limit. */
    private static ?Imported_Media $imported_media = null;

    /**
     * The posts the most recent restore moved to the trash because it undid
     * their creation (issue #822): id, post_type and title of each, so the
     * rollback tools can say where a created item went.
     *
     * @var array<int, array{id: int, post_type: string, title: string}>
     */
    private static array $trashed = [];

    /**
     * Refusal code: the operation was made by someone the caller may not undo for.
     *
     * @api pro
     */
    public const REFUSED_NOT_OWNER = 'rollback_not_owner';

    /**
     * Refusal code: undoing the operation takes a capability the caller lacks.
     *
     * @api pro
     */
    public const REFUSED_CAPABILITY = 'rollback_capability_required';

    /**
     * Codes of the refusals a rollback-operation reports as restored:false
     * with a warning (wpmcp-pro#311): the result carries the code as
     * refusal_code, and a preview reports the same code.
     * @api pro
     */
    public const REFUSED_ALREADY_UNDONE = 'rollback_already_undone';

    /**
     * Snapshot data key of a global class write's linked page undo points
     * (wpmcp-pro#494). The same string as Global_Classes_Store::LINKED_KEY:
     * the safety core never names an Elementor tool class, since not every
     * release flavor ships one (the flavor class guard).
     */
    private const LINKED_OPERATIONS_KEY = 'linked_operations';

    /**
     * Snapshot data key of the same page undo points as operation id =>
     * post id, the pages the write changed (wpmcp-pro#765). The same string
     * as Global_Classes_Store::LINKED_POSTS_KEY.
     */
    private const LINKED_POSTS_KEY = 'linked_posts';

    /**
     * Snapshot data key of the places posts held in their translation groups
     * (wpmcp-pro#1180). The same string as I18n\Translation_Links::KEY: not
     * every release flavor ships the translation tools.
     */
    private const TRANSLATION_LINKS_KEY = 'translation_links';

    /** @api pro */
    public const REFUSED_ERASED         = 'rollback_snapshot_erased';
    /** @api pro */
    public const REFUSED_POST           = 'rollback_post_refused';
    /** @api pro */
    public const REFUSED_BUDDYPRESS     = 'rollback_buddypress_refused';
    /** @api pro */
    public const REFUSED_BBPRESS        = 'rollback_bbpress_refused';
    /** @api pro */
    public const REFUSED_CRM            = 'rollback_crm_refused';
    /** @api pro */
    public const REFUSED_AMELIA         = 'rollback_amelia_refused';
    /** @api pro */
    public const REFUSED_CREATION       = 'rollback_creation_refused';
    /** @api pro */
    public const REFUSED_THEME_PAIR     = 'rollback_theme_pair_broken';
    /**
     * The file write's file cannot be put back: no usable path, a protected file or symlink, or its backup is gone.
     *
     * @api pro
     */
    public const REFUSED_FILE = 'rollback_file_refused';
    /**
     * A post the creation made is no longer the post it made (published or dated since, or a reclaimed id).
     *
     * @api pro
     */
    public const REFUSED_CREATION_CHANGED = 'rollback_creation_changed';
    /**
     * The other half of a theme switch pair was undone by another request while this undo ran.
     *
     * @api pro
     */
    public const REFUSED_THEME_PAIR_TAKEN = 'rollback_theme_pair_taken';
    /**
     * A FunnelKit A/B experiment is not as the write left it (changed or deleted since, or its snapshot is unreadable): nothing changed, the undo point stays live (wordpress-mcp#1652).
     * @api pro
     */
    public const REFUSED_EXPERIMENT_CHANGED = 'rollback_experiment_changed';
    /**
     * The object the undo would put back is gone (deleted since, or its plugin's data cannot be read): nothing changed, the undo point stays live (wordpress-mcp#1928).
     * @api pro
     */
    public const REFUSED_OBJECT_GONE = 'rollback_object_gone';
    /**
     * A file write's restore was attempted and kept by its own checks (issue #602): nothing changed.
     *
     * @api pro
     */
    public const FAILED_FILE = 'rollback_file_not_restored';
    /**
     * A creation's post could not be removed, trashed or deactivated during the restore.
     *
     * @api pro
     */
    public const FAILED_CREATION = 'rollback_creation_not_removed';

    /** The error code WordPress gives a tool call that throws a plain Mutation_Failed (MCP\Registrar::exception_error()). */
    private const THROWN_CODE = 'ability_callback_exception';

    /**
     * Refusals an undo can only meet once it holds its object locks or its
     * claim, which a preview (holding neither) cannot take: the undo set
     * changing while the locks are taken (wpmcp-pro#293), a lock that is
     * not free in time, the claim lost to another undo, and the other half
     * of a theme switch pair taken by another undo.
     */
    private const RECHECKED_UNDER_LOCK = [ 'rollback_set_changed', 'object_lock_timeout', self::REFUSED_ALREADY_UNDONE, self::REFUSED_THEME_PAIR_TAKEN ];

    /**
     * Outcomes an undo only learns by writing: a write that fails or is
     * reverted by its own check. A preview never promises success.
     */
    private const DECIDED_DURING_WRITE = [ self::FAILED_FILE, self::FAILED_CREATION, self::THROWN_CODE ];

    /**
     * What a session undo decides per undo point while it unwinds, after
     * newer points are restored: each skipped point is listed in its
     * warnings, and the session is not refused for it.
     */
    private const SESSION_SKIPS_DURING_UNWIND = [ self::REFUSED_CAPABILITY, self::REFUSED_POST, self::REFUSED_CREATION, self::REFUSED_CREATION_CHANGED, self::REFUSED_BUDDYPRESS, self::REFUSED_BBPRESS, self::REFUSED_CRM, self::REFUSED_AMELIA, self::REFUSED_FILE ];

    /** The refusal_code of the most recent restore_operation() refused with a warning, or ''. */
    private static string $refusal_code = '';

    /**
     * Why the most recent restore_operation() refused to act for the
     * current user, as the WP_Error the
     * rollback tools return, or null. Static like $warnings, so the bool
     * contract internal callers rely on stays as it is.
     */
    private static ?\WP_Error $refusal = null;

    /**
     * The conflicting objects the most recent non_conflicting undo skipped
     * (wpmcp-pro#225), so the rollback tools can report a partial restore.
     *
     * @var array<int, array<string, mixed>>
     */
    private static array $skipped = [];

    /**
     * The objects the most recent undo put back without being able to see
     * changes made outside WPMCP (wordpress-mcp#1913).
     *
     * @var list<string>
     */
    private static array $not_checked = [];

    /**
     * The pages the most recent undo of a global class write could not put
     * back because their linked undo points were pruned (wpmcp-pro#765), so
     * rollback-operation reports a partial restore naming them.
     *
     * @var array<int, int>
     */
    private static array $pages_not_restored = [];

    /**
     * The recovery session of the most recent forced undo, null when none
     * (wpmcp-pro#225). For a restore of 2.0.x undo points it also names the
     * legacy objects and whether each came back exactly as its undo point
     * holds it (verify_legacy()).
     *
     * @var array{session_id: string, operations: array<string, string>, legacy?: array<int, string>, labels?: array<string, string>, verified?: bool, verified_count?: int, unverified?: array<string, array<int, string>>, via?: string}|null
     */
    private static ?array $recovery = null;

    /**
     * The undo points a restore of legacy entries is verified against:
     * object key => the snapshot of its oldest row in the set, the state
     * the restore must land on.
     *
     * @var array<string, array<array-key, mixed>>
     */
    private static array $legacy_targets = [];

    /**
     * What the most recent undo actually did when that is not a plain
     * success: a theme switch pair that did not read back (status
     * incomplete, the differences, whether the previous pair was put back).
     *
     * @var array<string, mixed>
     */
    private static array $outcome = [];

    /** Undo points the most recent rollback-session recorded as undone, and how many were live. */
    private static int $rows_restored = 0;

    private static int $rows_live = 0;

    /** Why the most recent forced undo failed, and what it left: for the error the caller gets. */
    private static string $failure_note = '';

    /** How the most recent forced undo was authorized: approval or capability. */
    private static string $force_via = '';

    /**
     * The approval the current forced undo consumed, or '' (the capability,
     * or no force): named in its audit entry (wpmcp-pro#313).
     */
    private static string $force_approval_id = '';

    /**
     * Return and clear the recovery session of the most recent forced undo.
     *
     * @return array{session_id: string, operations: array<string, string>, legacy?: array<int, string>, labels?: array<string, string>, verified?: bool, verified_count?: int, unverified?: array<string, array<int, string>>, via?: string}|null
     * @api pro
     */
    public static function take_recovery(): ?array
    {
        $recovery       = self::$recovery;
        self::$recovery = null;
        return $recovery;
    }

    /**
     * Whether the current caller may force this undo now: a read-only
     * connection never; with an approval_id, the approval is consumed when
     * it matches this undo exactly; without one, the explicit capability
     * lets it through, and anyone else gets a pending approval to take to
     * wp-admin. Every outcome is audited.
     *
     * @param array<array-key, mixed>          $rows
     * @param array<int, array<string, mixed>> $entries
     */
    private static function force_authorization(string $action, string $target, array $rows, array $entries, string $approval_id, string $what): bool|\WP_Error
    {
        $details = [ 'action' => $action, 'target' => $target, 'id' => $approval_id ];
        if (Rollback_Approval::read_only()) {
            $error = self::force_read_only();
            Rollback_Audit::record('refused', $details + [ 'code' => $error->get_error_code() ]);
            return $error;
        }
        $binding = Rollback_Conflicts::binding($rows, $entries);
        if ('' === $approval_id) {
            if (Rollback_Approval::may_force_unattended()) {
                self::$force_via = 'capability';
                return true;
            }
            return Rollback_Approval::approval_required($action, $target, $binding, $what);
        }
        $consumed = Rollback_Approval::consume($approval_id, $action, $target, $binding);
        if ($consumed instanceof \WP_Error) {
            Rollback_Audit::record('refused', $details + [ 'code' => $consumed->get_error_code() ]);
            return $consumed;
        }
        self::$force_via         = 'approval';
        self::$force_approval_id = $approval_id;
        return true;
    }

    /**
     * After a forced undo: record on each recovery row the state the undo
     * left (so undoing the recovery is conflict-checked) and audit it.
     */
    private static function finish_force(string $action, string $target, bool $restored): bool
    {
        if (null === self::$recovery) {
            return $restored;
        }
        // Sealed whatever happened: the recovery rows record the state the
        // undo left (restored, or partly written before it failed), so the
        // recovery session can be undone, conflict-checked. The undone
        // undo points themselves never get a fingerprint here.
        Rollback_Conflicts::seal_recovery([ 'session_id' => self::$recovery['session_id'], 'operations' => self::$recovery['operations'] ]);
        // The compound outcome of the restore itself: a theme switch pair
        // that did not read back (apply_theme_pair()) makes the whole forced
        // undo incomplete, whatever else verified, so the result, its
        // verification fields and the audit all say incomplete.
        $pair_incomplete = 'incomplete' === (self::$outcome['status'] ?? null);
        $changed         = [];
        if ($restored) {
            self::verify_legacy();
        } else {
            $changed = self::changed_since_recovery();
            self::$failure_note = sprintf(
                'The forced restore failed and is not complete. %s Its state before the restore is kept as recovery session %s. The undo points keep their classification: a retry needs a new approval.',
                [] === $changed ? 'Nothing it covers reads back as changed.' : 'It may already have changed: ' . implode(', ', array_map(static fn (string $k): string => str_replace(':', ' ', $k), $changed)) . '.',
                self::$recovery['session_id']
            );
            self::warn(self::$failure_note);
        }
        // An unverifiable restore that did not read back as its undo point
        // is incomplete, never a plain success: restored is false, and the
        // recovery session (kept, as always) holds the state before it.
        $incomplete = $pair_incomplete || ($restored && [] !== (self::$recovery['legacy'] ?? []) && true !== (self::$recovery['verified'] ?? false));
        if ($pair_incomplete && null !== self::$recovery) {
            $unverified = self::$recovery['unverified'] ?? [];
            foreach (self::map_of(self::$outcome['differences'] ?? []) as $key => $names) {
                $unverified[ (string) $key ] = array_values(array_map(static fn (mixed $n): string => self::str_of($n), is_array($names) ? $names : []));
            }
            self::$recovery['verified']   = false;
            self::$recovery['unverified'] = $unverified;
        }
        $details = [
            'action'           => $action,
            'target'           => $target,
            'id'               => self::$force_approval_id,
            'via'              => self::$force_via,
            'recovery_session' => self::$recovery['session_id'],
        ];
        if ([] !== (self::$recovery['legacy'] ?? [])) {
            $details['conflict_detection']          = 'unavailable';
            $details['historical_conflict_checked'] = false;
            $details['authorization']               = self::authorization(self::$force_via);
            $details['warning']                     = implode(',', Rollback_Conflicts::warning_codes(self::$recovery['labels'] ?? []));
            $details['legacy']                      = self::$recovery['legacy'];
            if ($restored) {
                $details['verified'] = $incomplete ? 'no' : 'yes';
            }
            if ($incomplete) {
                $details['status'] = 'incomplete';
            }
        }
        if (! $restored) {
            $details['status'] = [] === $changed ? 'failed-unchanged' : 'failed-partial';
        }
        // Incomplete is never overwritten by success metadata.
        if ($pair_incomplete) {
            $details['status']      = 'incomplete';
            $details['verified']    = 'no';
            $details['compensated'] = true === (self::$outcome['compensated'] ?? false) ? 'yes' : 'no';
        }
        Rollback_Audit::record($incomplete ? 'incomplete' : ($restored ? 'forced' : 'force-failed'), $details);
        self::$legacy_targets = [];
        return $restored && ! $incomplete;
    }

    /**
     * The objects of the current forced undo that no longer read as their
     * recovery snapshot holds them (the state before the undo): what a
     * failed restore may already have written.
     *
     * @return array<int, string> Object keys.
     */
    private static function changed_since_recovery(): array
    {
        $changed = [];
        foreach (self::$recovery['operations'] ?? [] as $key => $operation_id) {
            $stored = Snapshot_Store::get_by_operation($operation_id);
            [ $type, $id ] = array_pad(explode(':', $key, 2), 2, '');
            if (! is_array($stored) || ! is_array($stored['snapshot'] ?? null) || [] !== Conflict_State::differences($stored['snapshot'], $type, 'post' === $type ? (int) $id : $id)) {
                $changed[] = $key;
            }
        }
        return $changed;
    }

    /** Return and clear the note of the most recent failed forced undo. */
    private static function take_failure_note(): string
    {
        $note               = self::$failure_note;
        self::$failure_note = '';
        return $note;
    }

    /**
     * Return and clear what the most recent undo actually did, when it was
     * not a plain success (see $outcome). Empty otherwise.
     *
     * @return array<string, mixed>
     * @api pro
     */
    public static function take_outcome(): array
    {
        $outcome       = self::$outcome;
        self::$outcome = [];
        return $outcome;
    }

    /**
     * Return the most recent rollback-session's counts: undo points
     * recorded as undone, and live ones left (refused, skipped or not
     * applied).
     *
     * @return array{rows_restored: int, rows_skipped: int}
     * @api pro
     */
    public static function take_session_counts(): array
    {
        $counts = [ 'rows_restored' => self::$rows_restored, 'rows_skipped' => max(0, self::$rows_live - self::$rows_restored) ];
        self::$rows_restored = 0;
        self::$rows_live     = 0;
        return $counts;
    }

    /**
     * The objects of these rows that this request does not hold a lock on:
     * an undo set that grew between taking the locks and re-reading it
     * under them (wpmcp-pro#293).
     *
     * @param array<array-key, mixed> $rows
     * @return array<int, string> Object keys.
     */
    private static function unlocked_objects(array $rows): array
    {
        $out = [];
        foreach (Object_Lock::objects_of_rows($rows) as $object) {
            if (! Object_Lock::is_held($object[0], $object[1])) {
                $out[] = $object[0] . ':' . (string) $object[1];
            }
        }
        return $out;
    }

    /**
     * The refusal of an undo whose set grew after its locks were taken.
     *
     * @param array<int, string> $unlocked
     */
    private static function set_changed(string $what, array $unlocked): \WP_Error
    {
        return new \WP_Error(
            'rollback_set_changed',
            sprintf(
                '%s refused: its undo points changed while it was taking its locks (%s now included, not locked). Nothing was changed and no approval was used. Retry.',
                $what,
                str_replace(':', ' ', implode(', ', $unlocked))
            ),
            [ 'status' => 409, 'unlocked' => $unlocked ]
        );
    }

    /**
     * Restore a theme switch pair as one unit (issue #869, wpmcp-pro#293):
     * claim every row in one write, apply each option and read both back.
     * When an apply throws, or either option does not hold what its undo
     * point holds (a write that failed without throwing, or a mismatch),
     * the previous pair is put back once (put_theme_pair_back(): both
     * options attempted, both read back), the claims are released in
     * finally whatever happens, and the outcome (status incomplete,
     * compensated, any compensation errors) is recorded. Never reports
     * success unless both read back. An apply exception is rethrown, its
     * message extended with the compensation result.
     *
     * @param array<int, array<array-key, mixed>> $snapshots The option snapshots to apply.
     * @param array<int, int>                     $ids       Ledger rows recorded as undone on success.
     * @return string restored, taken (another request claimed a row) or incomplete.
     */
    private static function apply_theme_pair(array $snapshots, array $ids, string $label): string
    {
        // Read before anything is claimed, still under the object locks: a
        // failure here leaves no undo point claimed.
        $before = [
            'template'   => get_option('template'),
            'stylesheet' => get_option('stylesheet'),
        ];
        if (! Snapshot_Store::claim_rows($ids)) {
            return 'taken';
        }
        $restored = false;
        $error    = null;
        $left     = [];
        try {
            // The apply and its read-back share one boundary: an exception
            // in either leads to compensation.
            try {
                foreach ($snapshots as $snapshot) {
                    self::apply_for_caller($snapshot);
                }
                foreach ($snapshots as $snapshot) {
                    $data = self::map_of($snapshot['data'] ?? []);
                    $name = self::str_of($data['name'] ?? '');
                    wp_cache_delete($name, 'options');
                    wp_cache_delete('alloptions', 'options');
                    if (self::str_of($data['value'] ?? '') !== self::str_of(get_option($name))) {
                        $left[] = $name;
                    }
                }
            } catch (\Throwable $e) {
                $error = $e;
            }
            if (null === $error && [] === $left) {
                $restored = true;
                Snapshot_Store::finish_rollback('', $ids);
                return 'restored';
            }
            // One bounded attempt to put the previous pair back.
            $back = self::put_theme_pair_back($before);
        } finally {
            if (! $restored) {
                Snapshot_Store::release_rollback('', $ids);
            }
        }
        self::$outcome = [
            'status'      => 'incomplete',
            'verified'    => false,
            'differences' => [ 'theme_pair' => null === $error ? $left : [ 'template', 'stylesheet' ] ],
            'compensated' => $back['ok'],
        ];
        if ([] !== $back['errors']) {
            self::$outcome['compensation_errors'] = $back['errors'];
        }
        $note = $back['ok']
            ? 'The previous template and stylesheet were put back and read back as before; the undo points stay live.'
            : sprintf(
                'Warning: putting the previous template and stylesheet back could not be verified%s, so the active theme may be a broken pair: check it now. The undo points stay live; nothing was retried.',
                [] === $back['errors'] ? '' : ' (' . implode('; ', $back['errors']) . ')'
            );
        self::warn(sprintf(
            'Incomplete: %s: the theme switch pair did not read back as its undo points hold it (%s), so nothing is reported restored. %s',
            $label,
            null === $error ? implode(', ', $left) : 'the write failed: ' . $error->getMessage(),
            $note
        ));
        if (null !== $error) {
            if ($back['ok']) {
                throw $error;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the MCP response.
            throw new Mutation_Failed($error->getMessage() . ' ' . $note, 0, $error);
        }
        return 'incomplete';
    }

    /**
     * Write the template and stylesheet back as they were: both are
     * attempted even when one throws, then both are read back. One attempt;
     * nothing is retried.
     *
     * @param array<string, mixed> $before
     * @return array{ok: bool, errors: array<int, string>}
     */
    private static function put_theme_pair_back(array $before): array
    {
        $errors = [];
        foreach ($before as $name => $value) {
            try {
                update_option($name, $value);
            } catch (\Throwable $e) {
                $errors[] = sprintf('%s: %s', $name, $e->getMessage());
            }
        }
        $ok = true;
        foreach ($before as $name => $value) {
            try {
                wp_cache_delete($name, 'options');
                wp_cache_delete('alloptions', 'options');
                // Each option is read back on its own: a mismatch on the
                // first never skips the second.
                $matches = self::str_of(get_option($name)) === self::str_of($value);
                if (! $matches) {
                    $errors[] = sprintf('%s: compensation read-back mismatch', $name);
                }
                $ok = $matches && $ok;
            } catch (\Throwable $e) {
                $ok       = false;
                $errors[] = sprintf('%s read-back: %s', $name, $e->getMessage());
            }
        }
        return [ 'ok' => $ok && [] === $errors, 'errors' => $errors ];
    }

    /**
     * The other half of a theme switch undo point (issue #869), in any
     * state, or null.
     *
     * @param array<array-key, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function theme_partner_row(array $row): ?array
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        if (! Theme_Switch_Snapshot::is_theme_option($snapshot)) {
            return null;
        }
        $partner_id = Theme_Switch_Snapshot::partner_id($snapshot);
        /** @var array<string, mixed>|null $partner */
        $partner    = '' === $partner_id ? null : Snapshot_Store::get_by_operation($partner_id);

        return is_array($partner) ? $partner : null;
    }

    /**
     * The page undo points a global class write linked (wpmcp-pro#494), or
     * those of the other posts a link-post-translations call moved
     * (wpmcp-pro#1180), in any state. A linked id with no row (a page
     * Elementor left unchanged, whose undo point was removed) is skipped.
     *
     * @param array<array-key, mixed> $row
     * @return array<int, array<string, mixed>>
     */
    private static function linked_rows(array $row): array
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        if (! in_array($snapshot['object_type'] ?? null, Snapshot_Store::LINKED_GROUP_TYPES, true)) {
            return [];
        }
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $ids  = is_array($data[ self::LINKED_OPERATIONS_KEY ] ?? null) ? $data[ self::LINKED_OPERATIONS_KEY ] : [];
        $out  = [];
        foreach ($ids as $id) {
            $linked = is_string($id) && '' !== $id ? Snapshot_Store::get_by_operation($id) : null;
            if (is_array($linked) && is_array($linked['snapshot'] ?? null) && 'post' === ($linked['snapshot']['object_type'] ?? null)) {
                /** @var array<string, mixed> $linked */
                $out[] = $linked;
            }
        }

        return $out;
    }

    /**
     * The pages a global class write changed whose linked undo point is no
     * longer there (wpmcp-pro#765): the history cap pruned it, so an undo
     * brings the class back without that page's references. Only rows that
     * record their pages (LINKED_POSTS_KEY) can say; others list none.
     *
     * @param array<array-key, mixed> $row
     * @return array<int, int> post ids
     */
    private static function pages_without_undo_point(array $row): array
    {
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : [];
        if ('elementor_global_classes' !== ($snapshot['object_type'] ?? null)) {
            return [];
        }
        $data  = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $pages = is_array($data[ self::LINKED_POSTS_KEY ] ?? null) ? $data[ self::LINKED_POSTS_KEY ] : [];
        $lost  = [];
        foreach ($pages as $page_operation => $post_id) {
            if (is_string($page_operation) && '' !== $page_operation && null === Snapshot_Store::get_by_operation($page_operation)) {
                $lost[] = self::int_of($post_id);
            }
        }
        sort($lost);

        return $lost;
    }

    /**
     * Report the pages a restored global class write could not put back
     * (wpmcp-pro#765): a warning naming them, and the list rollback-operation
     * returns as pages_not_restored with partial:true.
     *
     * @param array<int, int> $lost
     */
    private static function report_pages_not_restored(string $operation_id, array $lost): void
    {
        if ([] === $lost) {
            return;
        }
        self::$pages_not_restored = $lost;
        self::warn(sprintf(
            'operation %s: %d page(s) using the deleted global class lost their undo points to the snapshot history limit and still lack its references: post id(s) %s. Re-apply the class on them by hand.',
            $operation_id,
            count($lost),
            implode(', ', $lost)
        ));
    }

    /**
     * Return and clear the pages the most recent undo could not put back
     * (wpmcp-pro#765).
     *
     * @return array<int, int>
     * @api pro
     */
    public static function take_pages_not_restored(): array
    {
        $lost                     = self::$pages_not_restored;
        self::$pages_not_restored = [];
        return $lost;
    }

    /**
     * The undo unit of one operation (issue #869, wpmcp-pro#293, #311): its
     * own row, one half of a theme switch with its live partner, or a global
     * class write with the live page undo points it linked (wpmcp-pro#494:
     * the pages Elementor's cleanup rewrote when a class was deleted). Strict
     * undo and preview both resolve it here, so a preview checks, lists and
     * judges exactly the rows the undo would.
     *
     * refusal: the caller may not undo the partner or a linked page
     * ([code, message]); the unit is then the row alone and nothing more is
     * asked.
     * broken: why putting the pair back would leave a broken template and
     * stylesheet pair, or null.
     * linked: the live linked rows, applied after the row itself.
     *
     * @param array<array-key, mixed> $row
     * @return array{rows: array<int, array<string, mixed>>, partner: array<string, mixed>|null, refusal: array{0: string, 1: string}|null, broken: string|null, linked: array<int, array<string, mixed>>}
     */
    private static function operation_unit(array $row, string $operation_id): array
    {
        /** @var array<string, mixed> $row */
        $unit = [ 'rows' => [ $row ], 'partner' => null, 'refusal' => null, 'broken' => null, 'linked' => [] ];
        foreach (self::linked_rows($row) as $linked) {
            if (null !== Snapshot_Store::rolled_back_at($linked)) {
                continue; // Undone on its own already: nothing of it to put back.
            }
            // The unit is undone together, so the caller must be allowed to
            // undo every page in it.
            $refused = self::operation_refusal($linked, (array) $linked['snapshot']);
            if (null !== $refused) {
                $unit['refusal'] = [ $refused[0], sprintf('operation %s refused: its linked page operation %s cannot be undone by you: %s Nothing was changed.', $operation_id, self::str_of($linked['operation_id'] ?? ''), $refused[1]) ];
                $unit['linked']  = [];
                $unit['rows']    = [ $row ];
                return $unit;
            }
            $unit['linked'][] = $linked;
            $unit['rows'][]   = $linked;
        }
        if (! Theme_Switch_Snapshot::is_theme_option((array) ($row['snapshot'] ?? []))) {
            return $unit;
        }
        $partner = self::theme_partner_row($row);
        if (null !== $partner && null === Snapshot_Store::rolled_back_at($partner)) {
            // The pair is undone together, so the caller must be allowed to
            // undo both halves.
            $refused = self::operation_refusal($partner, (array) $partner['snapshot']);
            if (null !== $refused) {
                $unit['refusal'] = [ $refused[0], sprintf('operation %s refused: its paired theme switch operation %s cannot be undone by you: %s Nothing was changed.', $operation_id, self::str_of($partner['operation_id'] ?? ''), $refused[1]) ];
                return $unit;
            }
            $unit['partner'] = $partner;
            $unit['rows'][]  = $partner;
        }
        $broken = Theme_Switch_Snapshot::refusal(array_map(static fn (array $r): array => (array) $r['snapshot'], $unit['rows']));
        if (null !== $broken) {
            $unit['broken'] = sprintf('operation %s refused: %s Nothing was changed.', $operation_id, $broken);
        }
        return $unit;
    }

    /**
     * The pre-write decision of a rollback-operation (wpmcp-pro#311): the
     * refusals the undo can decide by reading, before it consumes an
     * approval, claims or writes anything, in the undo's order and with the
     * undo's codes: authorization, already undone, an erased snapshot, a
     * refused post, BuddyPress, bbPress, CRM and Amelia dependents, a
     * creation since built on, the theme switch pair, the edit lock, the
     * conflict check, and the restore's own read-only checks (a file write's
     * path and backup, a db_rows snapshot's table, columns and capability, a
     * creation whose post changed since). It makes no writes of its own; it
     * runs the same read-only third-party hooks as the undo
     * (wpmcp_rollback_post_refusal, wpmcp_respect_edit_locks, Elementor's
     * pre-execute guard). restore_operation_locked() and preview_operation()
     * both call it; the undo adds its locks, the approval, the claim and the
     * writes on top (RECHECKED_UNDER_LOCK, DECIDED_DURING_WRITE).
     *
     * $under_lock runs where the undo rechecks its locks (once the unit is
     * resolved) and returns that refusal, or null. A preview holds no lock
     * and passes null (RECHECKED_UNDER_LOCK names what it cannot see).
     *
     * Refusal kinds: refuse (authorization: a 403 WP_Error), error (the
     * WP_Error the tool returns), warn (restored:false, the message in the
     * warnings, the code as refusal_code), throw (the undo throws the
     * exception; the tool call fails with ability_callback_exception). unit
     * and entries are set once the unit is resolved.
     *
     * @param array<array-key, mixed>                        $row
     * @param (callable(array<int, array<string, mixed>>): ?\WP_Error)|null $under_lock
     * @return array{refusal: array{kind: string, code: string, message: string, error: \WP_Error|null, exception?: \Throwable}|null, unit: array{rows: array<int, array<string, mixed>>, partner: array<string, mixed>|null, refusal: array{0: string, 1: string}|null, broken: string|null, linked: array<int, array<string, mixed>>}|null, entries: array<int, array<string, mixed>>}
     */
    private static function operation_decision(array $row, string $operation_id, string $mode, ?callable $under_lock = null): array
    {
        $out      = [ 'refusal' => null, 'unit' => null, 'entries' => [] ];
        $snapshot = (array) ($row['snapshot'] ?? []);
        $what     = sprintf('operation %s', $operation_id);
        // Authorized for the current user before anything else is asked:
        // whose operation it is, then what undoing it takes now.
        $refused = self::operation_refusal($row, $snapshot);
        if (null !== $refused) {
            $out['refusal'] = self::decided('refuse', $refused[0], sprintf('%s refused: %s', $what, $refused[1]));
            return $out;
        }
        // An undone operation is never applied again (issue #593): its
        // before-image predates every write made since, so a second undo
        // would wipe newer work, and a delete's undo would insert one more
        // copy of what it deleted.
        $undone = Snapshot_Store::rolled_back_at($row);
        if (null !== $undone) {
            $out['refusal'] = self::decided('warn', self::REFUSED_ALREADY_UNDONE, self::already_undone($operation_id, $undone));
            return $out;
        }
        // Each refusal below leaves the undo point live and retryable.
        $checks = [
            // A personal data erasure redacted this snapshot (issue #478).
            self::REFUSED_ERASED     => static fn (): ?string => Snapshot_Redactor::is_erased($snapshot) ? Snapshot_Redactor::refusal($snapshot) : null,
            self::REFUSED_POST       => static fn (): ?string => self::refused_post($snapshot),
            // Undoing a BuddyPress group create would delete rows it did
            // not make (issue #489).
            self::REFUSED_BUDDYPRESS => static fn (): ?string => BuddyPress_Rows_Snapshot::refusal($snapshot),
            // Undoing a bbPress create that later posts were made under
            // would delete them with it.
            self::REFUSED_BBPRESS    => static fn (): ?string => BbPress_Posts_Snapshot::refusal($snapshot),
            // Mail a CRM write sent cannot be unsent, and a campaign sent
            // since its draft was edited is not edited back (issue #477).
            self::REFUSED_CRM        => static fn (): ?string => Crm_Rows_Snapshot::refusal($snapshot),
            // Undoing an Amelia write that later bookings depend on (issue #499).
            self::REFUSED_AMELIA     => static fn (): ?string => Amelia_Rows_Snapshot::refusal($snapshot),
            // Undoing a create-menu or create-user that something has since
            // built on (issue #598): refused before the claim, so it stays
            // retryable once the menu or user is back as the call left it.
            self::REFUSED_CREATION   => static fn (): ?string => self::creation_refusal($snapshot),
        ];
        foreach ($checks as $code => $check) {
            $refused = $check();
            if (null !== $refused) {
                $out['refusal'] = self::decided('warn', $code, sprintf('%s refused: %s', $what, $refused));
                return $out;
            }
        }
        // One theme switch is one undo (issue #869): either half puts both
        // the template and the stylesheet back, and no undo may leave them
        // as a broken pair. The pair is one compound unit from here on
        // (wpmcp-pro#293): both live undo points are re-read under both
        // locks, both are conflict-checked, a force is approved for both,
        // and both are claimed, restored and verified together.
        $unit = self::operation_unit($row, $operation_id);
        if (null !== $unit['refusal']) {
            $out['refusal'] = self::decided('refuse', $unit['refusal'][0], $unit['refusal'][1]);
            return $out;
        }
        if (null !== $unit['broken']) {
            $out['refusal'] = self::decided('warn', self::REFUSED_THEME_PAIR, $unit['broken']);
            return $out;
        }
        $out['unit'] = $unit;
        // Every object of the unit is under a lock this request took.
        $error = null === $under_lock ? null : $under_lock($unit['rows']);
        if ($error instanceof \WP_Error) {
            $out['refusal'] = self::decided('error', (string) $error->get_error_code(), $error->get_error_message(), $error);
            return $out;
        }
        // Another user is editing the post this would restore (issue #452).
        $locked = Edit_Lock::restore_refusal($unit['rows']);
        if (null !== $locked) {
            $out['refusal'] = self::decided('warn', (string) $locked->get_error_code(), sprintf('%s refused: %s', $what, $locked->get_error_message()));
            return $out;
        }
        // Something changed the object since this operation (a person, a
        // plugin, a later operation): undoing it would overwrite that, so
        // the undo is refused and nothing changes (wpmcp-pro#225, #31).
        // A theme switch pair is checked as a whole.
        $entries        = Rollback_Conflicts::check($unit['rows']);
        $out['entries'] = $entries;
        // A fingerprint this build cannot read refuses in every mode. An
        // undo point with no fingerprint (legacy: released 2.0.x;
        // missing_fingerprint: its write did not complete the record) is
        // refused by a strict undo; force and non_conflicting decide on
        // top of this (restore_operation_locked()), as they do conflicts.
        $error = null;
        if ([] !== Rollback_Conflicts::invalid($entries)) {
            $error = Rollback_Conflicts::invalid_refusal($what, $entries);
        } elseif ([] !== Rollback_Conflicts::unverifiable($entries) && Rollback_Conflicts::STRICT === $mode) {
            $error = Rollback_Conflicts::legacy_refusal($what, $entries);
        } elseif ([] !== Rollback_Conflicts::conflicts($entries) && ! in_array($mode, [ Rollback_Conflicts::FORCE, Rollback_Conflicts::NON_CONFLICTING ], true)) {
            $error = Rollback_Conflicts::refusal($what, $entries);
        }
        if (null !== $error) {
            $out['refusal'] = self::decided('error', (string) $error->get_error_code(), $error->get_error_message(), $error);
            return $out;
        }
        // A non_conflicting undo with conflicts or unfingerprinted points
        // skips the restore, so it never reaches the restore's own checks.
        if (Rollback_Conflicts::NON_CONFLICTING === $mode && ([] !== Rollback_Conflicts::conflicts($entries) || [] !== Rollback_Conflicts::unverifiable($entries))) {
            return $out;
        }
        // The restore's own read-only checks, asked here so they refuse
        // before an approval is consumed or the undo point is claimed, and
        // a preview reports them.
        $out['refusal'] = self::restore_refusal($snapshot);
        return $out;
    }

    /**
     * The refusal the restore of $snapshot would meet before it writes,
     * decided by reading only, or null. The restore asks the same checks
     * (File_Write_Snapshot::restore(), apply_db_rows_snapshot()).
     *
     * @param array<array-key, mixed> $snapshot
     * @return array{kind: string, code: string, message: string, error: \WP_Error|null, exception?: \Throwable}|null
     */
    private static function restore_refusal(array $snapshot): ?array
    {
        $type = self::str_of($snapshot['object_type'] ?? '');
        if (File_Write_Snapshot::TYPE === $type) {
            $refused = File_Write_Snapshot::refusal($snapshot);
            return null === $refused ? null : self::decided('warn', self::REFUSED_FILE, $refused);
        }
        if ('db_rows' === $type) {
            $refused = self::db_rows_refusal($snapshot);
            if (null === $refused) {
                return null;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- db_rows_refusal() escapes what it interpolates.
            $e                    = new Mutation_Failed($refused);
            $decided              = self::decided('throw', self::THROWN_CODE, \WPMCP\MCP\Registrar::plain_text($refused));
            $decided['exception'] = $e;
            return $decided;
        }
        if (Post_Creation_Snapshot::OBJECT_TYPE === $type) {
            $refused = self::creation_changed($snapshot);
            return null === $refused ? null : self::decided('warn', self::REFUSED_CREATION_CHANGED, $refused);
        }
        // A build-page's page whose id another post reclaimed is never
        // deleted, in any mode, force included (wpmcp-pro#326). A page the
        // build created and someone changed since is a conflict instead
        // (Rollback_Conflicts::page_build_entry()).
        if (Page_Build_Undo::TYPE === $type) {
            $refused = Page_Build_Undo::reclaimed_refusal($snapshot);
            return null === $refused ? null : self::decided('warn', self::REFUSED_CREATION_CHANGED, $refused);
        }
        // An A/B experiment changed since its write (stopped or started
        // again, a winner declared) is refused before the claim, in every
        // mode, so the undo point stays live: undoing the later change
        // first makes this one undoable again (wordpress-mcp#1652).
        if (FunnelKit_Experiment_Snapshot::TYPE === $type) {
            $refused = FunnelKit_Experiment_Snapshot::refusal($snapshot);
            return null === $refused ? null : self::decided('warn', self::REFUSED_EXPERIMENT_CHANGED, $refused);
        }
        // An object deleted since is refused the same way: undoing its
        // delete first makes this one undoable again (wordpress-mcp#1928).
        $gone = Gone_Object::reason($snapshot);
        return null === $gone ? null : self::decided('warn', self::REFUSED_OBJECT_GONE, $gone);
    }

    /**
     * The warning of the first post a creation made that is no longer the
     * post it made (published or dated since, or a reclaimed id), or null.
     * apply_post_create_snapshot() leaves such a post untouched.
     *
     * @param array<array-key, mixed> $snapshot
     */
    private static function creation_changed(array $snapshot): ?string
    {
        $data    = self::map_of($snapshot['data'] ?? []);
        $created = (array) ($data['created'] ?? []);
        foreach (array_reverse($created) as $entry) {
            $entry   = (array) $entry;
            $post_id = self::int_of($entry['post_id'] ?? 0);
            $current = $post_id > 0 ? get_post($post_id) : null;
            if (! $current instanceof \WP_Post || (($entry['post_type'] ?? null) === $current->post_type && ($entry['post_date_gmt'] ?? null) === $current->post_date_gmt)) {
                continue;
            }
            return self::creation_changed_warning($post_id, $entry, $current);
        }
        return null;
    }

    /**
     * Why a created post is left untouched (issue #756): a draft has no
     * post_date_gmt until it is published or dated, so for one created as
     * a draft a mismatch is a later change, not proof of a reclaimed id.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function creation_changed_warning(int $post_id, array $entry, \WP_Post $current): string
    {
        if (($entry['post_type'] ?? null) === $current->post_type && '0000-00-00 00:00:00' === ($entry['post_date_gmt'] ?? null)) {
            return "Post {$post_id} was published or dated after this operation created it as a draft, so it may not be the post this operation created; it was left untouched. Undo the later operations on it first, newest first, or roll back the whole session.";
        }
        return "Post {$post_id} is not the post this operation created (the id was reclaimed); it was left untouched.";
    }

    /**
     * The pre-write decision of a rollback-session (wpmcp-pro#311), as
     * operation_decision(): the refusals the session undo decides for the
     * whole session before it writes, in its order and with its codes
     * (ownership, a pruned or erased session, authorization of every live
     * point, the edit lock, the conflict check, a strict undo's theme pair,
     * a db_rows point whose restore is refused).
     * It makes no writes of its own and runs the same read-only third-party
     * hooks as the undo; shared by restore_session_locked() and
     * preview_session(). A session refusal is
     * thrown by the undo, so each carries the exception the undo throws and
     * the error code the tool call returns for it.
     *
     * Ownership and authorization refusals are thrown here, in both.
     * Per-undo-point skips are decided during the unwind, not here
     * (SESSION_SKIPS_DURING_UNWIND).
     *
     * @param (callable(array<int, array<string, mixed>>): ?\Throwable)|null $under_lock
     * @return array{refusal: array{code: string, message: string, exception: \Throwable}|null, rows: array<int, array<string, mixed>>, live: array<int, array<string, mixed>>, entries: array<int, array<string, mixed>>}
     * @throws Mutation_Failed When the caller may not undo the session.
     */
    private static function session_decision(string $session_id, string $mode, ?callable $under_lock = null): array
    {
        $out = [ 'refusal' => null, 'rows' => [], 'live' => [], 'entries' => [] ];
        self::assert_session_owner($session_id);
        $pruned = Snapshot_Store::is_loose_session($session_id) ? 0 : Snapshot_Store::pruned_rows_for_session($session_id);
        if ($pruned > 0) {
            $out['refusal'] = self::thrown(new Mutation_Failed(sprintf(
                'Session "%s" can no longer be rolled back: %d of its undo points were pruned from snapshot history (a newer run replaced it, or it fell outside the history the site keeps). Restoring the rest would undo only part of it, so nothing was restored.',
                esc_html($session_id),
                absint($pruned)
            )));
            return $out;
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows        = Snapshot_Store::list_by_session($session_id); // newest first
        $out['rows'] = $rows;
        // No rows left of a run pruned long enough ago to have left the
        // exact per-session counts (issue #442): it cannot be rolled back,
        // which must not read as "0 restored".
        if ([] === $rows && ! Snapshot_Store::is_loose_session($session_id) && Snapshot_Store::was_session_pruned($session_id)) {
            $out['refusal'] = self::thrown(new Mutation_Failed(sprintf(
                'Session "%s" can no longer be rolled back: its undo points were pruned from snapshot history (a newer run replaced it, or it fell outside the history the site keeps). Nothing was restored.',
                esc_html($session_id)
            )));
            return $out;
        }
        // Re-read under the locks: every object it now restores must be one
        // this request locked, or the session grew after the locks were
        // taken. Refused before any approval is consumed or anything is
        // written (wpmcp-pro#293).
        $error = null === $under_lock ? null : $under_lock(array_values(array_filter($rows, static fn (array $r): bool => null === Snapshot_Store::rolled_back_at($r))));
        if ($error instanceof \Throwable) {
            $out['refusal'] = self::thrown($error);
            return $out;
        }
        // Undo points already undone, by rollback-operation, the Restore
        // button or an earlier rollback-session, are never applied again
        // (issue #593).
        $live        = array_values(array_filter($rows, static fn(array $r): bool => null === Snapshot_Store::rolled_back_at($r)));
        $out['live'] = $live;
        // All or nothing, for the current user:
        // one operation they may not undo, by ownership or by capability,
        // refuses the whole session before anything is restored.
        self::assert_session_authorized($session_id, $live);
        // All or nothing, like a pruned run: a session whose undo points
        // include one a personal data erasure redacted (issue #478) cannot
        // be put back whole, so none of it is.
        $erased = self::erased_rows($live);
        if ($erased > 0) {
            $out['refusal'] = self::thrown(new Mutation_Failed(sprintf(
                'Session "%s" can no longer be rolled back: %d of its undo points had personal data removed by a personal data erasure request, so restoring them would write placeholders back over real data. Nothing was restored.',
                esc_html($session_id),
                absint($erased)
            )));
            return $out;
        }
        // All or nothing: while another user is editing a post the session
        // changed, nothing is restored (issue #452).
        $locked = Edit_Lock::restore_refusal($live);
        if (null !== $locked) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Locked escapes the message it is given.
            $out['refusal'] = self::thrown(new Post_Locked($locked));
            return $out;
        }
        // All or nothing: an object the session changed that something else
        // changed since refuses the whole session (wpmcp-pro#225, #31).
        // Undo points without a fingerprint: refused unless forced with
        // approval; force and non_conflicting decide on top of this.
        $entries        = Rollback_Conflicts::check($rows);
        $out['entries'] = $entries;
        $what           = sprintf('Session "%s"', $session_id);
        $error          = null;
        $strict         = ! in_array($mode, [ Rollback_Conflicts::FORCE, Rollback_Conflicts::NON_CONFLICTING ], true);
        if ([] !== Rollback_Conflicts::invalid($entries)) {
            $error = Rollback_Conflicts::invalid_refusal($what, $entries);
        } elseif ([] !== Rollback_Conflicts::unverifiable($entries) && Rollback_Conflicts::STRICT === $mode) {
            $error = Rollback_Conflicts::legacy_refusal($what, $entries);
        } elseif ([] !== Rollback_Conflicts::conflicts($entries) && $strict) {
            $error = Rollback_Conflicts::refusal($what, $entries);
        }
        if (null !== $error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            $out['refusal'] = self::thrown(new Rollback_Conflict($error));
            return $out;
        }
        // The theme options a strict session puts back must leave a sound
        // template and stylesheet pair (issue #869). Force and
        // non_conflicting ask it again after deciding which rows stay.
        if ($strict && [] !== $live) {
            $refused = self::session_theme_refusal($session_id, $live);
            if (null !== $refused) {
                $out['refusal'] = self::thrown($refused);
                return $out;
            }
        }
        // A db_rows point the unwind would apply but whose restore is
        // refused (its table, primary key or columns) is refused here,
        // before anything is written, instead of failing the unwind half
        // way (wpmcp-pro#311). A non_conflicting undo decides per point.
        if (Rollback_Conflicts::NON_CONFLICTING !== $mode) {
            foreach ($live as $r) {
                try {
                    $snapshot = Snapshot::unserialize(self::str_of($r['before_blob'] ?? ''));
                } catch (\RuntimeException $e) {
                    continue; // Skipped and reported by the unwind.
                }
                if ('db_rows' !== ($snapshot['object_type'] ?? '') || ! self::may_restore($snapshot)) {
                    continue;
                }
                $refused = self::db_rows_refusal($snapshot);
                if (null !== $refused) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- db_rows_refusal() escapes what it interpolates.
                    $out['refusal'] = self::thrown(new Mutation_Failed(sprintf('Session "%s" cannot be rolled back: operation %s: %s Nothing was restored.', esc_html($session_id), esc_html(self::str_of($r['operation_id'] ?? '')), $refused)));
                    return $out;
                }
            }
        }
        return $out;
    }

    /**
     * The session undo's refusal when the theme options it puts back would
     * be a broken pair (issue #869), or null.
     *
     * @param array<int, array<array-key, mixed>> $live
     */
    private static function session_theme_refusal(string $session_id, array $live): ?Mutation_Failed
    {
        $refused = Theme_Switch_Snapshot::session_refusal($live);
        return null === $refused ? null : new Mutation_Failed(sprintf(
            'Session "%s" cannot be rolled back: %s Nothing was restored.',
            esc_html($session_id),
            esc_html($refused)
        ));
    }

    /**
     * One refusal of operation_decision().
     *
     * @return array{kind: string, code: string, message: string, error: \WP_Error|null}
     */
    private static function decided(string $kind, string $code, string $message, ?\WP_Error $error = null): array
    {
        return [ 'kind' => $kind, 'code' => $code, 'message' => $message, 'error' => $error ];
    }

    /**
     * One refusal of session_decision(): the exception the undo throws and
     * the error code its tool call returns.
     *
     * @return array{code: string, message: string, exception: \Throwable}
     */
    private static function thrown(\Throwable $e): array
    {
        $code = $e instanceof Post_Write_Refused ? (string) $e->error()->get_error_code() : self::THROWN_CODE;
        $message = \WPMCP\MCP\Registrar::plain_text($e instanceof Post_Write_Refused ? $e->error()->get_error_message() : $e->getMessage());
        return [ 'code' => $code, 'message' => $message, 'exception' => $e ];
    }

    /**
     * Before a forced undo applies anything: authorize it, save the
     * verified recovery snapshot, and, for legacy entries, note what the
     * restore is verified against afterwards. Returns the authorization
     * refusal, or null when the undo may go ahead.
     *
     * @param array<array-key, mixed>          $rows
     * @param array<int, array<string, mixed>> $entries
     */
    private static function begin_force(string $action, string $target, array $rows, array $entries, string $approval_id, string $what, string $undoing): ?\WP_Error
    {
        $authorized = self::force_authorization($action, $target, $rows, $entries, $approval_id, $undoing);
        if ($authorized instanceof \WP_Error) {
            return $authorized;
        }
        // A theme switch pair is one unit: when either option is forced,
        // both are saved, so the recovery session restores a valid pair.
        $also = [];
        foreach (array_merge(Rollback_Conflicts::conflicts($entries), Rollback_Conflicts::unverifiable($entries)) as $e) {
            if ('option' === ($e['object_type'] ?? '') && in_array($e['object_id'] ?? '', Theme_Switch_Snapshot::OPTIONS, true)) {
                $also = [ 'option:template', 'option:stylesheet' ];
            }
        }
        try {
            $recovery = Rollback_Conflicts::save_recovery($entries, $also);
        } catch (\Throwable $e) {
            // The force was authorized (an approval may already be
            // consumed) but its recovery could not be prepared, so no
            // restore began and finish_force() has nothing to audit: the
            // outcome is recorded here, with no recovery session, as none
            // was completed (wpmcp-pro#313).
            Rollback_Audit::record('aborted', [
                'action'  => $action,
                'target'  => $target,
                'id'      => self::$force_approval_id,
                'via'     => self::$force_via,
                'status'  => 'restore-not-started',
                'failure' => 'recovery-preparation: ' . \WPMCP\MCP\Registrar::plain_text($e->getMessage()),
            ]);
            throw $e;
        }
        $recovery['via'] = self::$force_via;
        self::$recovery  = $recovery;
        if ([] !== Rollback_Conflicts::conflicts($entries)) {
            self::warn(self::forced_note($what, $entries));
        }
        $legacy = Rollback_Conflicts::unverifiable($entries);
        if ([] === $legacy) {
            return null;
        }
        $keys   = array_map(static fn (array $e): string => self::str_of($e['object_type'] ?? '') . ':' . self::str_of($e['object_id'] ?? ''), $legacy);
        $labels = [];
        foreach ($legacy as $i => $e) {
            $labels[ $keys[ $i ] ] = self::str_of($e['status'] ?? '');
        }
        $recovery['legacy'] = $keys;
        $recovery['labels'] = $labels;
        self::$recovery     = $recovery;
        // The state each legacy object must land on: the before-image of
        // its oldest undo point in the set (a session unwinds to it).
        $ordered = array_values(array_filter($rows, 'is_array'));
        usort($ordered, static fn (array $a, array $b): int => self::int_of($a['id'] ?? 0) <=> self::int_of($b['id'] ?? 0));
        foreach ($ordered as $row) {
            $key = Rollback_Conflicts::row_key($row);
            if (null === $key || ! in_array($key, $keys, true) || isset(self::$legacy_targets[ $key ])) {
                continue;
            }
            // Session rows carry the stored blob, not the decoded snapshot.
            $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : (Snapshot_Store::get_by_operation(self::str_of($row['operation_id'] ?? ''))['snapshot'] ?? null);
            if (is_array($snapshot)) {
                self::$legacy_targets[ $key ] = $snapshot;
            }
        }
        self::warn(sprintf(
            '%s: %s restored undo points without a conflict fingerprint (%s): conflict detection unavailable, so changes made to them since were not detected and are overwritten. Their state before this restore was saved first as recovery session %s; undo that session to bring it back.',
            implode(', ', Rollback_Conflicts::warning_codes($legacy)),
            $what,
            implode(', ', array_map(static fn (string $k): string => str_replace(':', ' ', $k) . ' (' . $labels[ $k ] . ')', $keys)),
            $recovery['session_id']
        ));
        return null;
    }

    /**
     * After a restore of legacy entries: read each object back and compare
     * it with the before-image it was restored to. Records the result on
     * the recovery (verified, and any parts that differ) and warns when one
     * did not come back exactly.
     */
    private static function verify_legacy(): void
    {
        if (null === self::$recovery || [] === (self::$recovery['legacy'] ?? [])) {
            return;
        }
        $unverified = [];
        // Every unverifiable object must have a target to verify against:
        // a missing one is never read as verified.
        foreach (self::$recovery['legacy'] as $key) {
            if (! isset(self::$legacy_targets[ $key ])) {
                $unverified[ $key ] = [ 'no verification target' ];
            }
        }
        foreach (self::$legacy_targets as $key => $snapshot) {
            [ $type, $id ] = array_pad(explode(':', $key, 2), 2, '');
            $left          = Conflict_State::differences($snapshot, $type, 'post' === $type ? (int) $id : $id);
            if ([] !== $left) {
                $unverified[ $key ] = $left;
            }
        }
        self::$recovery['verified']   = [] === $unverified && [] !== self::$legacy_targets;
        self::$recovery['verified_count'] = count(self::$recovery['legacy']) - count($unverified);
        self::$recovery['unverified'] = $unverified;
        $session                      = self::$recovery['session_id'];
        foreach ($unverified as $key => $left) {
            self::warn(sprintf('Incomplete: %s was written, but reads back different from its undo point in: %s, so the restore is not reported as done. Check it; recovery session %s holds its state before the restore.', str_replace(':', ' ', $key), implode(', ', $left), $session));
        }
    }

    /** @param array<int, array<string, mixed>> $entries */
    private static function forced_note(string $what, array $entries): string
    {
        $names = array_map(
            static fn (array $e): string => (is_string($e['object_type'] ?? null) ? $e['object_type'] : '') . ' ' . (is_scalar($e['object_id'] ?? null) ? (string) $e['object_id'] : ''),
            Rollback_Conflicts::conflicts($entries)
        );
        return sprintf(
            '%s was forced over changes made since to %s. Their state before this undo was saved first as a recovery session; undo that session to bring those changes back.',
            $what,
            implode(', ', $names)
        );
    }

    /**
     * A rollback result for a restore of 2.0.x undo points: conflict
     * detection unavailable, which objects, and whether each read back as
     * its undo point holds it.
     *
     * @param array<string, mixed> $out
     * @param array<string, mixed> $recovery take_recovery().
     * @return array<string, mixed>
     * @api pro
     */
    public static function legacy_result(array $out, array $recovery): array
    {
        $legacy = is_array($recovery['legacy'] ?? null) ? $recovery['legacy'] : [];
        if ([] === $legacy) {
            return $out;
        }
        $out['conflict_detection']          = 'unavailable';
        $out['historical_conflict_checked'] = false;
        $out['authorization']               = self::authorization(is_string($recovery['via'] ?? null) ? $recovery['via'] : '');
        $out['recovery_session_id']         = $recovery['session_id'] ?? '';
        $labels                             = is_array($recovery['labels'] ?? null) ? $recovery['labels'] : [];
        $out['warning_codes']               = Rollback_Conflicts::warning_codes($labels);
        $out['marker']                      = in_array(Rollback_Conflicts::LEGACY, $labels, true) ? Rollback_Conflicts::LEGACY_MARKER : Rollback_Conflicts::MISSING_MARKER;
        $out['legacy_objects']              = array_values($legacy);
        $out['labels']                      = $labels;
        $out['verified']                    = true === ($recovery['verified'] ?? false);
        $out['restorations_expected']       = count($legacy);
        $out['restorations_verified']       = is_int($recovery['verified_count'] ?? null) ? $recovery['verified_count'] : 0;
        // Restored only when every object read back as its undo point holds
        // it; otherwise incomplete, with the differences left.
        $out['status'] = $out['verified'] ? 'restored' : 'incomplete';
        if (! $out['verified']) {
            if (array_key_exists('restored', $out)) {
                $out['restored'] = false;
            }
            $out['differences'] = is_array($recovery['unverified'] ?? null) ? $recovery['unverified'] : [];
        }
        return $out;
    }

    /**
     * A non_conflicting result's skipped objects: the conflicts under
     * skipped_conflicts (as before), the 2.0.x undo points under
     * skipped_legacy with the legacy markers (wpmcp-pro#293).
     *
     * @param array<string, mixed>             $out
     * @param array<int, array<string, mixed>> $skipped take_skipped().
     * @return array<string, mixed>
     * @api pro
     */
    public static function skipped_result(array $out, array $skipped): array
    {
        $out['skipped_conflicts'] = Rollback_Conflicts::conflicts($skipped);
        $legacy                   = Rollback_Conflicts::unverifiable($skipped);
        if ([] !== $legacy) {
            $out['skipped_legacy']              = $legacy;
            $out['historical_conflict_checked'] = false;
            $out['warning_codes']               = Rollback_Conflicts::warning_codes($legacy);
        }
        return $out;
    }

    /** How a forced restore was authorized, as results and the audit log name it. */
    private static function authorization(string $via): string
    {
        return 'approval' === $via ? 'human_approved' : ('capability' === $via ? 'capability' : 'none');
    }

    /**
     * Return and clear the objects ("type id") the most recent undo put back
     * without checking for changes made outside WPMCP.
     *
     * @return list<string>
     */
    public static function take_not_checked(): array
    {
        $names             = self::$not_checked;
        self::$not_checked = [];
        return $names;
    }

    /**
     * Return and clear the objects the most recent non_conflicting undo skipped.
     *
     * @return array<int, array<string, mixed>>
     * @api pro
     */
    public static function take_skipped(): array
    {
        $skipped       = self::$skipped;
        self::$skipped = [];
        return $skipped;
    }

    /**
     * Return and clear the authorization refusal of the most recent restore_operation().
     *
     * @api pro
     */
    public static function take_refusal(): ?\WP_Error
    {
        $refusal       = self::$refusal;
        self::$refusal = null;
        return $refusal;
    }

    /**
     * Return and clear the refusal_code of the most recent restore_operation() refused with a warning (wpmcp-pro#311).
     *
     * @api pro
     */
    public static function take_refusal_code(): string
    {
        $code               = self::$refusal_code;
        self::$refusal_code = '';
        return $code;
    }

    /**
     * Record an authorization refusal: a warning, and the WP_Error the tools return.
     *
     * @param array<string, mixed> $data
     */
    private static function refuse(string $code, string $message, array $data = []): void
    {
        self::warn($message);
        self::$refusal = new \WP_Error($code, $message, [ 'status' => 403 ] + $data);
    }

    /** A string read of a loosely typed snapshot or ledger value: '' for anything else. */
    private static function str_of(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    /** An int read of a loosely typed snapshot or ledger value: 0 for anything else. */
    private static function int_of(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    /**
     * An array read of a loosely typed snapshot value: [] for anything else.
     *
     * @return array<array-key, mixed>
     */
    /**
     * The scope keys a post restore is limited to, as the rollback set them
     * on the snapshot (Conflict_State::RESTORE_KEYS), or null for the whole post.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<int, string>|null
     */
    private static function restore_keys_of(array $snapshot): ?array
    {
        $keys = self::map_of($snapshot['data'] ?? [])[ Conflict_State::RESTORE_KEYS ] ?? null;
        return is_array($keys) ? array_values(array_map(static fn (mixed $k): string => self::str_of($k), $keys)) : null;
    }

    /**
     * $snapshot limited to the parts its object's conflict entry restores
     * (Rollback_Conflicts::restore_keys()); a post, term, user or comment
     * snapshot only, and only when the entry has a footprint.
     *
     * @param array<array-key, mixed>                $snapshot
     * @param array<string, array<int, string>|null> $restore_keys
     * @return array<array-key, mixed>
     */
    private static function scoped(array $snapshot, array $restore_keys): array
    {
        $type = self::str_of($snapshot['object_type'] ?? '');
        if (in_array($type, Conflict_State::PART_TYPES, true)) {
            $keys = $restore_keys[ $type . ':' . self::str_of($snapshot['object_id'] ?? '') ] ?? null;
            return is_array($keys) ? Conflict_State::limited_to($snapshot, $keys) : $snapshot;
        }
        if ('post' !== $type) {
            return $snapshot;
        }
        $keys = $restore_keys[ 'post:' . self::str_of($snapshot['object_id'] ?? '') ] ?? null;
        if (! is_array($keys)) {
            return $snapshot;
        }
        $data                                  = self::map_of($snapshot['data'] ?? []);
        $data[ Conflict_State::RESTORE_KEYS ] = $keys;
        $snapshot['data']                      = $data;
        return $snapshot;
    }

    private static function map_of(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * Whether the current user may undo, by ownership alone, an operation
     * that $author made. Everyone may undo their own. Below manage_options
     * nobody may undo anyone else's: the rollback tools sit at edit_posts,
     * so operation ownership is what keeps one user's undo to their own
     * changes. On a network, an operation a super
     * admin made, or one made with no user (cron, WP-CLI without --user),
     * is undone by someone else only by a super admin, since a site
     * admin holds manage_options too. Code running with no user is not
     * acting for anyone (refused_post()) and is not refused.
     * @api pro
     */
    public static function may_undo_operation_of(int $author): bool
    {
        $user = get_current_user_id();
        if (0 === $user || $author === $user) {
            return true;
        }
        if (! current_user_can('manage_options')) {
            return false;
        }
        if (! is_multisite() || is_super_admin()) {
            return true;
        }
        return $author > 0 && ! is_super_admin($author);
    }

    /** Why the current user may not undo an operation $author made, or null (may_undo_operation_of()). */
    private static function owner_refusal(int $author): ?string
    {
        if (self::may_undo_operation_of($author)) {
            return null;
        }
        if (is_multisite() && current_user_can('manage_options')) {
            return 0 === $author
                ? 'it was made outside any user account, so only a network administrator can undo it.'
                : 'it was made by a network administrator, so only a network administrator can undo it.';
        }
        return 0 === $author
            ? 'it was made outside any user account, so only a site administrator can undo it.'
            : 'it was made by another user, so only they or a site administrator can undo it.';
    }

    /**
     * Why the current user may not undo this ledger row, as [code, reason],
     * or null when they may: ownership first, then every capability the
     * snapshot's restore takes (restore_capabilities(), and edit_post or
     * delete_post per post).
     *
     * @param array<array-key, mixed> $row
     * @param array<array-key, mixed> $snapshot
     * @return array{0: string, 1: string}|null
     */
    private static function operation_refusal(array $row, array $snapshot): ?array
    {
        $owner = self::owner_refusal(self::int_of($row['user_id'] ?? 0));
        if (null !== $owner) {
            return [ self::REFUSED_NOT_OWNER, $owner ];
        }
        if (! self::may_restore($snapshot)) {
            return [ self::REFUSED_CAPABILITY, self::capability_message($snapshot, 'its snapshot') ];
        }
        $post = self::post_capability_refusal($snapshot);
        return null === $post ? null : [ self::REFUSED_CAPABILITY, $post ];
    }

    /**
     * Return and clear the posts the most recent restore moved to the trash.
     *
     * @api pro
     */
    public static function take_trashed(): array
    {
        $trashed       = self::$trashed;
        self::$trashed = [];
        return $trashed;
    }

    /**
     * Return and clear the warnings accumulated by the most recent restore.
     *
     * @api pro
     */
    public static function take_warnings(): array
    {
        $warnings       = self::$warnings;
        self::$warnings = [];
        return $warnings;
    }

    private static function warn(string $message): void
    {
        self::$warnings[] = $message;
    }

    private static function warn_if(?string $message): void
    {
        if (null !== $message) {
            self::warn($message);
        }
    }

    /**
     * What undoing one operation would do, without doing it (wpmcp-pro#225):
     * the object it restores, the hash the operation left, the hash now and
     * whether they conflict. Asks the same ownership and capability checks
     * as the undo, so it names nothing the caller could not undo.
     *
     * @return array<string, mixed>|\WP_Error
     * @api pro
     */
    public static function preview_operation(string $operation_id, string $mode = Rollback_Conflicts::STRICT, string $approval_id = ''): array|\WP_Error
    {
        self::ensure_ledger_schema();
        $row = Snapshot_Store::get_by_operation($operation_id);
        if (null === $row) {
            return new \WP_Error('operation_not_found', sprintf('No undo point exists for operation %s.', $operation_id));
        }
        // The undo's own decision in the mode asked for (wpmcp-pro#311,
        // wordpress-mcp#1921): the same unit, the same refusals in the same
        // order, the same codes.
        $decision = self::operation_decision($row, $operation_id, $mode);
        $refusal  = $decision['refusal'];
        if (null !== $refusal && 'refuse' === $refusal['kind']) {
            return new \WP_Error($refusal['code'], $refusal['message'], [ 'status' => 403, 'operation_id' => $operation_id ]);
        }
        $undone  = Snapshot_Store::rolled_back_at($row);
        $unit    = $decision['unit'];
        $entries = $decision['entries'];
        if (null === $unit && null === $undone) {
            // Refused before the unit was checked: still list what it would
            // restore and each object's status.
            $unit    = self::operation_unit($row, $operation_id);
            $entries = null === $unit['refusal'] ? Rollback_Conflicts::check($unit['rows']) : [];
        }
        $blocked = array_merge(Rollback_Conflicts::conflicts($entries), Rollback_Conflicts::unverifiable($entries));
        $skips   = null === $refusal && Rollback_Conflicts::NON_CONFLICTING === $mode ? $blocked : [];
        if (null === $refusal && [] !== $blocked && Rollback_Conflicts::FORCE === $mode && null !== $unit) {
            $refusal = self::force_preview_refusal('operation', $operation_id, $unit['rows'], $entries, $approval_id, sprintf('Undoing operation %s', $operation_id));
        }
        $preview = [
            'preview'        => true,
            'mode'           => $mode,
            'operation_id'   => $operation_id,
            'already_undone' => null !== $undone,
            'would_restore'  => null === $refusal && [] === $skips,
            'summary'        => Rollback_Conflicts::summary($entries),
            'objects'        => $entries,
        ];
        if (null !== $unit && null === $unit['refusal'] && null !== $unit['partner']) {
            $preview['paired_operation_id'] = self::str_of($unit['partner']['operation_id'] ?? '');
        }
        if (null !== $unit && null === $unit['refusal'] && [] !== $unit['linked']) {
            $preview['linked_operation_ids'] = array_map(static fn (array $r): string => self::str_of($r['operation_id'] ?? ''), $unit['linked']);
        }
        $lost = self::pages_without_undo_point($row);
        if ([] !== $lost) {
            $preview['pages_not_restored'] = $lost;
        }
        if ([] !== $skips) {
            $preview['partial'] = true;
            $preview            = self::skipped_result($preview, $skips);
        }
        if (null !== $refusal) {
            $preview['refused']      = $refusal['message'];
            $preview['refusal_code'] = $refusal['code'];
        }
        $preview['rechecked_under_lock'] = self::RECHECKED_UNDER_LOCK;
        $preview['decided_during_write'] = self::DECIDED_DURING_WRITE;

        return self::mode_preview($preview, $entries, $mode);
    }

    /**
     * What undoing a session would do, without doing it: one entry per
     * object its live undo points restore, as preview_operation().
     *
     * @return array<string, mixed>
     * @throws Mutation_Failed When the caller may not undo the session.
     * @api pro
     */
    public static function preview_session(string $session_id, string $mode = Rollback_Conflicts::STRICT, string $approval_id = ''): array
    {
        self::ensure_ledger_schema();
        // The session undo's own decision in the mode asked for
        // (wpmcp-pro#311, wordpress-mcp#1921).
        $decision = self::session_decision($session_id, $mode);
        $refusal  = $decision['refusal'];
        $rows     = $decision['rows'];
        $live     = $decision['live'];
        $entries  = $decision['entries'];
        if (null !== $refusal && [] === $entries && [] !== $rows) {
            // Refused before the conflict check: still list each object.
            $entries = Rollback_Conflicts::check($rows);
        }
        // What the undo decides after session_decision(), with its own code:
        // the approval a force needs, the objects non_conflicting leaves
        // alone, and the theme pair of what remains.
        $blocked = array_merge(Rollback_Conflicts::conflicts($entries), Rollback_Conflicts::unverifiable($entries));
        $undoes  = $live;
        $skips   = [];
        if (null === $refusal && [] !== $blocked) {
            if (Rollback_Conflicts::FORCE === $mode) {
                $refusal = self::force_preview_refusal('session', $session_id, $rows, $entries, $approval_id, sprintf('Undoing session "%s"', $session_id));
            } elseif (Rollback_Conflicts::NON_CONFLICTING === $mode) {
                $skips  = $blocked;
                $undoes = self::live_of(self::rows_left($rows, $entries));
            }
        }
        if (null === $refusal && [] !== $undoes) {
            $theme   = self::session_theme_refusal($session_id, $undoes);
            $refusal = null === $theme ? null : self::thrown($theme);
        }
        $undone_ids = null === $refusal ? self::operation_ids($undoes) : [];
        $preview    = [
            'preview'        => true,
            'mode'           => $mode,
            'session_id'     => $session_id,
            'operations'     => count($live),
            'already_undone' => count($rows) - count($live),
            'would_restore'  => [] !== $undone_ids,
            'would_restore_operation_ids' => $undone_ids,
            'summary'        => Rollback_Conflicts::summary($entries),
            'objects'        => $entries,
        ];
        if (null !== $refusal) {
            $preview['refused']      = $refusal['message'];
            $preview['refusal_code'] = $refusal['code'];
        }
        if ([] !== $skips) {
            $preview['partial']                  = true;
            $preview['would_skip_operation_ids'] = array_values(array_diff(self::operation_ids($live), self::operation_ids($undoes)));
            $preview                             = self::skipped_result($preview, $skips);
        }
        $preview['rechecked_under_lock'] = self::RECHECKED_UNDER_LOCK;
        $preview['decided_during_write'] = self::DECIDED_DURING_WRITE;
        // Not a verdict on the session: the undo skips an undo point it may
        // not restore (these codes) while it unwinds, after the newer ones
        // are restored, and lists it in its warnings.
        $preview['skips_decided_during_unwind'] = self::SESSION_SKIPS_DURING_UNWIND;

        $preview = self::mode_preview($preview, $entries, $mode);
        $start   = [] === $undone_ids ? null : self::pruned_start_note($session_id, $rows);
        if (null !== $start) {
            $preview['note'] = trim(self::str_of($preview['note'] ?? '') . ' ' . $start);
        }

        return $preview;
    }

    /**
     * The refusal a forced undo over conflicts would meet for want of an
     * approval, or null when it would go through. Reads only: it requests no
     * approval, uses none and audits nothing (wordpress-mcp#1921).
     *
     * @param array<array-key, mixed>          $rows
     * @param array<int, array<string, mixed>> $entries
     * @return array{kind: string, code: string, message: string, error: \WP_Error|null, exception?: \Throwable}|null
     */
    private static function force_preview_refusal(string $action, string $target, array $rows, array $entries, string $approval_id, string $what): ?array
    {
        $error = null;
        if (Rollback_Approval::read_only()) {
            $error = self::force_read_only();
        } elseif ('' !== $approval_id) {
            $record = Rollback_Approval::check($approval_id, $action, $target, Rollback_Conflicts::binding($rows, $entries));
            $error  = $record instanceof \WP_Error ? $record : null;
        } elseif (! Rollback_Approval::may_force_unattended()) {
            $error = Rollback_Approval::approval_needed(Rollback_Conflicts::binding($rows, $entries), $what);
        }
        return null === $error ? null : self::decided('error', (string) $error->get_error_code(), $error->get_error_message(), $error);
    }

    private static function force_read_only(): \WP_Error
    {
        return new \WP_Error('rollback_force_read_only', 'A read-only connection cannot force a rollback. Nothing was restored.', [ 'status' => 403 ]);
    }

    /**
     * The rows a non_conflicting session undo still works on: without those
     * of conflicting and unfingerprinted objects. A theme switch is one unit
     * (issue #869): skipping either half skips both. Shared by the undo and
     * its preview.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private static function rows_left(array $rows, array $entries): array
    {
        $skip = Rollback_Conflicts::skip_keys($entries);
        if (isset($skip['option:template']) || isset($skip['option:stylesheet'])) {
            $skip['option:template']   = true;
            $skip['option:stylesheet'] = true;
        }
        return Rollback_Conflicts::without_conflicts($rows, $skip);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function live_of(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => null === Snapshot_Store::rolled_back_at($r)));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<string> Sorted.
     */
    private static function operation_ids(array $rows): array
    {
        $ids = array_values(array_map(static fn (array $r): string => self::str_of($r['operation_id'] ?? ''), $rows));
        sort($ids);
        return $ids;
    }

    /**
     * legacy_preview(), with what the mode asks of a person: a
     * non_conflicting undo skips, so it needs no approval; a forced one over
     * conflicts does, unless the preview found it may go through.
     *
     * @param array<string, mixed>             $preview
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private static function mode_preview(array $preview, array $entries, string $mode): array
    {
        $preview = self::legacy_preview($preview, $entries);
        if (Rollback_Conflicts::NON_CONFLICTING === $mode) {
            unset($preview['approval_required']);
        } elseif (Rollback_Conflicts::FORCE === $mode && [] !== Rollback_Conflicts::conflicts($entries)) {
            $preview['approval_required'] = true;
        }
        return $preview;
    }

    /**
     * A preview with legacy entries (2.0.x undo points) says so at the top:
     * historical conflict detection is unavailable, and restoring them
     * needs a person's approval.
     *
     * @param array<string, mixed>             $preview
     * @param array<int, array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    private static function legacy_preview(array $preview, array $entries): array
    {
        $legacy = Rollback_Conflicts::unverifiable($entries);
        if ([] === $legacy) {
            return $preview;
        }
        $preview['conflict_detection']          = 'unavailable';
        $preview['historical_conflict_checked'] = false;
        $preview['approval_required']           = true;
        $preview['warning_codes']               = Rollback_Conflicts::warning_codes($legacy);
        $preview['note']               = sprintf(
            '%s: %d object(s) have undo points without a conflict fingerprint (legacy: recorded by WPMCP 2.0.x; missing_fingerprint: the write did not complete the record): %s. Each lists the differences a restore would make now. A strict rollback refuses them and non_conflicting skips them; mode "force" asks a site manager to approve the restore in wp-admin, and the approval is refused if they change after it.',
            implode(', ', $preview['warning_codes']),
            count($legacy),
            Rollback_Conflicts::LEGACY_MARKER
        );
        return $preview;
    }

    /** @api pro */
    public static function restore_operation(string $operation_id, string $mode = Rollback_Conflicts::STRICT, string $approval_id = ''): bool
    {
        // The object's mutation lock is held while the undo rechecks
        // conflicts and restores, so a WPMCP write of it waits instead of
        // landing between the check and the restore (wpmcp-pro#225).
        // A theme switch is one compound undo (issue #869, wpmcp-pro#293):
        // both option locks are taken, in Object_Lock's deterministic order.
        // A global class write's linked pages are locked with it (wpmcp-pro#494).
        $row     = Snapshot_Store::get_by_operation($operation_id);
        $partner = is_array($row) ? self::theme_partner_row($row) : null;
        $locked  = is_array($row) ? array_merge(null !== $partner ? [ $row, $partner ] : [ $row ], self::linked_rows($row)) : [];

        return Object_Lock::hold(
            Object_Lock::objects_of_rows($locked),
            static function () use ($operation_id, $mode, $approval_id): bool {
                try {
                    $restored = self::restore_operation_locked($operation_id, $mode, $approval_id);
                    Undo_Recovery::settle();
                } catch (\Throwable $e) {
                    Undo_Recovery::settle();
                    $note = self::finish_force('operation', $operation_id, false) ? '' : self::take_failure_note();
                    if ('' !== $note) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the MCP response.
                        throw new Mutation_Failed($e->getMessage() . ' ' . $note, 0, $e);
                    }
                    throw $e;
                }
                return self::finish_force('operation', $operation_id, $restored);
            }
        );
    }

    /** restore_operation() with the object's lock held. */
    private static function restore_operation_locked(string $operation_id, string $mode, string $approval_id): bool
    {
        self::$warnings  = [];
        self::$trashed   = [];
        self::$imported_media = null;
        self::$refusal   = null;
        self::$refusal_code = '';
        self::$skipped   = [];
        self::$pages_not_restored = [];
        self::$recovery  = null;
        self::$force_via = '';
        self::$force_approval_id = '';
        self::$legacy_targets = [];
        self::$failure_note   = '';
        self::$outcome        = [];
        self::ensure_ledger_schema();
        $row = Snapshot_Store::get_by_operation($operation_id);
        if (! $row) {
            return false;
        }
        // Every refusal before anything is claimed or written is decided by
        // operation_decision(), which the preview shares (wpmcp-pro#311);
        // the lock recheck runs inside it, where it always ran.
        $decision = self::operation_decision(
            $row,
            $operation_id,
            $mode,
            static function (array $rows) use ($operation_id): ?\WP_Error {
                $unlocked = self::unlocked_objects($rows);
                return [] === $unlocked ? null : self::set_changed(sprintf('operation %s', $operation_id), $unlocked);
            }
        );
        $refusal = $decision['refusal'];
        if (null !== $refusal) {
            if ('throw' === $refusal['kind'] && isset($refusal['exception'])) {
                throw $refusal['exception'];
            }
            if ('refuse' === $refusal['kind']) {
                self::refuse($refusal['code'], $refusal['message'], [ 'operation_id' => $operation_id ]);
            } else {
                self::warn($refusal['message']);
                if (null !== $refusal['error']) {
                    self::$refusal = $refusal['error'];
                } else {
                    self::$refusal_code = $refusal['code'];
                }
            }
            return false;
        }
        $unit = $decision['unit'];
        if (null === $unit) {
            return false; // Unreachable: a decision without a refusal has resolved its unit.
        }
        $partner = $unit['partner'];
        $rows    = $unit['rows'];
        $entries = $decision['entries'];
        // The parts of the object the undo restores, kept before a force
        // clears the entries.
        $restore_keys = Rollback_Conflicts::restore_keys($entries);
        // force: only with a person's approval (or the explicit capability),
        // and only after the state it overwrites is saved as a verified
        // recovery snapshot (wpmcp-pro#225, Rollback_Approval). It also
        // restores undo points without a fingerprint, with the same approval.
        if (([] !== Rollback_Conflicts::conflicts($entries) || [] !== Rollback_Conflicts::unverifiable($entries)) && Rollback_Conflicts::FORCE === $mode) {
            $refused = self::begin_force('operation', $operation_id, $rows, $entries, $approval_id, sprintf('operation %s', $operation_id), sprintf('Undoing operation %s', $operation_id));
            if (null !== $refused) {
                self::warn($refused->get_error_message());
                self::$refusal = $refused;
                return false;
            }
            $entries = [];
        }
        if (([] !== Rollback_Conflicts::conflicts($entries) || [] !== Rollback_Conflicts::unverifiable($entries)) && Rollback_Conflicts::NON_CONFLICTING === $mode) {
            // Its object (or either half of its theme switch pair)
            // conflicts, or has no fingerprint, so a partial restore
            // restores nothing; the undo points stay live (wpmcp-pro#225,
            // #293).
            self::$skipped = array_merge(Rollback_Conflicts::conflicts($entries), Rollback_Conflicts::unverifiable($entries));
            if ([] !== Rollback_Conflicts::conflicts($entries)) {
                self::warn(Rollback_Conflicts::skipped_note(sprintf('operation %s', $operation_id), $entries, false));
            }
            if ([] !== Rollback_Conflicts::unverifiable($entries)) {
                self::warn(Rollback_Conflicts::legacy_skipped_note(sprintf('operation %s', $operation_id), $entries));
            }
            return false;
        }
        foreach (Rollback_Conflicts::take_back_notes($operation_id, $entries) as $note) {
            self::warn($note);
        }
        self::$not_checked = Rollback_Conflicts::not_checked($entries);
        Undo_Recovery::save($rows, $entries);
        // Claimed before it is applied, atomically, so two undos racing for
        // the same operation cannot both apply it. Released again when the
        // restore throws, or when a file restore is refused by its own site
        // check (issue #602), so a failed undo stays retryable. A theme
        // switch claims BOTH halves in one write: if either is taken, nothing
        // is written, so the pair is never half applied (issue #869).
        // The pair is applied, read back and, if it does not hold, put back
        // as one unit (apply_theme_pair()).
        if (null !== $partner) {
            $applied = self::apply_theme_pair([ (array) $row['snapshot'], (array) $partner['snapshot'] ], [ self::int_of($row['id'] ?? 0), self::int_of($partner['id'] ?? 0) ], sprintf('operation %s', $operation_id));
            if ('restored' !== $applied) {
                if ('taken' === $applied) {
                    self::warn(sprintf('operation %s refused: it or its paired theme switch operation %s was undone by another request while this undo ran. Nothing was changed.', $operation_id, self::str_of($partner['operation_id'] ?? '')));
                    self::$refusal_code = self::REFUSED_THEME_PAIR_TAKEN;
                }
                return false;
            }
            self::warn(sprintf(
                'operation %s was one half of a theme switch: its paired operation %s was undone with it, so the template and stylesheet are back together.',
                $operation_id,
                $partner['operation_id']
            ));
            return true;
        }
        $lost = self::pages_without_undo_point($row);
        if ([] !== $unit['linked']) {
            $applied = self::apply_linked_unit($rows, $restore_keys, $operation_id, [] === $lost);
            if ($applied) {
                self::report_pages_not_restored($operation_id, $lost);
            }
            return $applied;
        }
        if (! Snapshot_Store::claim_rollback($operation_id)) {
            $row = Snapshot_Store::get_by_operation($operation_id);
            self::warn(self::already_undone($operation_id, $row ? (string) Snapshot_Store::rolled_back_at($row) : ''));
            self::$refusal_code = self::REFUSED_ALREADY_UNDONE;
            return false;
        }
        try {
            self::apply_for_caller(self::scoped(self::map_of($row['snapshot']), $restore_keys));
        } catch (\Throwable $e) {
            Snapshot_Store::release_rollback($operation_id);
            // The failed restore of an ordinary undo is this plugin's own
            // write: the state it left becomes the after-state, so a retry
            // is not refused as a conflict with itself. A forced restore
            // (over a conflict, or of an undo point without a fingerprint)
            // never gets one this way: its undo point keeps its
            // classification, and a retry needs a fresh approval
            // (wpmcp-pro#293).
            if (null === self::$recovery) {
                $failed = self::map_of($row['snapshot']);
                Conflict_State::record_after($operation_id, self::str_of($failed['object_type'] ?? ''), $failed['object_id'] ?? '');
            }
            throw $e;
        }
        if (self::restore_failed($row['snapshot'])) {
            Snapshot_Store::release_rollback($operation_id);
            self::$refusal_code = match (self::map_of($row['snapshot'])['object_type'] ?? '') {
                File_Write_Snapshot::TYPE           => self::FAILED_FILE,
                FunnelKit_Experiment_Snapshot::TYPE => self::REFUSED_EXPERIMENT_CHANGED,
                Post_Creation_Snapshot::OBJECT_TYPE, Page_Build_Undo::TYPE, 'media_import' => self::FAILED_CREATION,
                default                             => self::REFUSED_OBJECT_GONE,
            };
            return false;
        }
        Snapshot_Store::finish_rollback($operation_id);
        self::report_pages_not_restored($operation_id, $lost);
        return true;
    }

    /**
     * Undo a global class write and its linked page undo points, or a link
     * of translations and the other posts it moved, as one unit
     * (wpmcp-pro#494, #1180): every row is claimed in one write, so a racing undo
     * either takes all of them or none, then the class set (or the
     * translation groups) is put back
     * first and each page after it, scoped to its own restore keys. A throw
     * releases every claim, and each page records the state it was left in
     * as its after-state, as the single-row restore does, so a retry is not
     * refused as a conflict with this undo itself.
     *
     * @param array<int, array<string, mixed>>       $rows         The unit, the class row first.
     * @param array<string, array<int, string>|null> $restore_keys
     * @param bool                                   $complete     Every page the write changed still had its undo point (wpmcp-pro#765).
     */
    private static function apply_linked_unit(array $rows, array $restore_keys, string $operation_id, bool $complete = true): bool
    {
        $ids = array_map(static fn (array $r): int => self::int_of($r['id'] ?? 0), $rows);
        if (! Snapshot_Store::claim_rows($ids)) {
            self::warn(sprintf('operation %s refused: it or one of its linked page operations was undone by another request while this undo ran. Nothing was changed.', $operation_id));
            self::$refusal_code = self::REFUSED_ALREADY_UNDONE;
            return false;
        }
        try {
            foreach ($rows as $unit_row) {
                self::apply_for_caller(self::scoped(self::map_of($unit_row['snapshot'] ?? []), $restore_keys));
            }
        } catch (\Throwable $e) {
            Snapshot_Store::release_rollback('', $ids);
            if (null === self::$recovery) {
                foreach (array_slice($rows, 1) as $page_row) {
                    $page = self::map_of($page_row['snapshot'] ?? []);
                    Conflict_State::record_after(self::str_of($page_row['operation_id'] ?? ''), 'post', $page['object_id'] ?? 0);
                }
            }
            throw $e;
        }
        Snapshot_Store::finish_rollback('', $ids);
        if ('post' === (self::map_of($rows[0]['snapshot'] ?? null)['object_type'] ?? '')) {
            self::warn(sprintf('operation %s linked translations: the %d other post(s) it changed were put back with it.', $operation_id, count($rows) - 1));
            return true;
        }
        self::warn(sprintf(
            $complete
                ? 'operation %s deleted a global class that %d page(s) used: their linked operations were undone with it, so the class and its references are back.'
                : 'operation %s deleted a global class: the class is back, with its references on the %d page(s) whose linked operations were undone with it.',
            $operation_id,
            count($rows) - 1
        ));

        return true;
    }

    /**
     * Whether the restore of $snapshot just now left its object as it was:
     * a file write whose file its own site check kept (issue #602), or a
     * creation whose post was left untouched (issue #756, and a build-page's
     * page, wpmcp-pro#326), or an A/B experiment left as it is because it
     * changed since the write (wordpress-mcp#1652; rollback-session reaches
     * it without the pre-claim check), or an imported file that is used
     * elsewhere (wpmcp-pro#1186), or an object that is gone
     * (wordpress-mcp#1928). Such an undo point was not applied,
     * so it is not recorded as undone.
     */
    private static function restore_failed(array $snapshot): bool
    {
        $type = $snapshot['object_type'] ?? '';
        if (File_Write_Snapshot::TYPE === $type) {
            return ! File_Write_Snapshot::last_restored();
        }
        if (FunnelKit_Experiment_Snapshot::TYPE === $type) {
            return ! FunnelKit_Experiment_Snapshot::last_restored();
        }
        if (null !== Gone_Object::reason($snapshot)) {
            return true;
        }
        return in_array($type, [ Post_Creation_Snapshot::OBJECT_TYPE, Page_Build_Undo::TYPE, 'media_import' ], true) && self::$creation_untouched;
    }

    /** The refusal for an operation that was already undone (issue #593). */
    private static function already_undone(string $operation_id, string $at): string
    {
        return sprintf(
            'operation %s refused: it was already undone%s (by rollback-operation, rollback-session or the Restore button), so nothing was changed. Undoing it again would overwrite every change made since.',
            $operation_id,
            '' === $at ? '' : ' at ' . $at . ' UTC'
        );
    }

    /**
     * Why undoing this creation row would delete more than the operation
     * made (issue #598), or null. Only create-menu, create-user and
     * create-tax-rate (issue #761) rows can be refused this way; every other
     * type returns null.
     */
    private static function creation_refusal(array $snapshot): ?string
    {
        return Menu_Creation_Snapshot::refusal($snapshot)
            ?? User_Creation_Snapshot::refusal($snapshot)
            ?? Wc_Tax_Rate_Creation_Snapshot::refusal($snapshot);
    }

    /**
     * Bring the ledger up to the current schema before an undo reads or
     * claims rolled_back_at, for a site that upgraded without an admin or
     * REST request since (WP-CLI, cron). One autoloaded option read when it
     * is current. An undo whose request was cut off is made available again
     * here too, before anything reads it as undone (wordpress-mcp#1931).
     */
    private static function ensure_ledger_schema(): void
    {
        if (class_exists('\\WPMCP\\Site_Tables')) {
            \WPMCP\Site_Tables::maybe_install();
        }
        if (Snapshot_Store::release_interrupted() > 0) {
            self::warn('An earlier undo ended before it finished, so its undo points are available again. Anything it had already put back counts as changed since.');
        }
    }

    /**
     * Why the current user may not undo this snapshot's change to a post,
     * or null when they may (issue #448). Undoing an edit writes the post
     * back, so it takes core's edit_post for it, the same capability the
     * edit itself took; undoing a creation trashes or deletes what was
     * created, so it takes delete_post for each. A post that is gone (a
     * force delete) has no meta capability to ask, so the type's own
     * edit_posts is asked for the caller's own post and edit_others_posts
     * for anyone else's. A row of a type that is no longer registered has
     * no capabilities at all and takes manage_options.
     *
     * Only the agent-facing entry points ask, like may_restore(): the unwind
     * of a mutation that threw is internal and never refused. With no
     * current user the restore is not being made on anyone's behalf (code
     * running outside any caller: cron, WP-CLI without --user, a tool's own
     * compensation), and every agent-facing path into a restore requires a
     * logged-in user holding edit_posts first, so there is no one to check.
     */
    private static function refused_post(array $snapshot): ?string
    {
        if (0 === get_current_user_id()) {
            return null;
        }
        $type = (string) ($snapshot['object_type'] ?? '');
        if ('post' === $type) {
            $post_id = (int) ($snapshot['object_id'] ?? 0);
            $post    = $post_id > 0 ? get_post($post_id) : null;
            $store   = self::refused_store($post instanceof \WP_Post ? (string) $post->post_type : (string) ($snapshot['data']['post']['post_type'] ?? ''), $post_id);
            if (null !== $store) {
                return $store;
            }
            if ($post instanceof \WP_Post) {
                return self::refused_post_capability('edit_post', $post) ?? self::refused_by_integration($post);
            }
            $row    = (array) ($snapshot['data']['post'] ?? []);
            $object = get_post_type_object((string) ($row['post_type'] ?? ''));
            if (! $object instanceof \WP_Post_Type) {
                return current_user_can('manage_options') ? null : sprintf('post %d is of a type that is no longer registered.', $post_id);
            }
            $mine       = get_current_user_id() > 0 && (int) ($row['post_author'] ?? 0) === get_current_user_id();
            $capability = (string) ($mine ? $object->cap->edit_posts : $object->cap->edit_others_posts);
            return current_user_can($capability) ? null : sprintf('you cannot edit post %d.', $post_id);
        }

        if (in_array($type, self::POST_CREATION_TYPES, true)) {
            foreach (self::created_post_ids($snapshot) as $post_id) {
                $post = $post_id > 0 ? get_post($post_id) : null;
                if ($post instanceof \WP_Post) {
                    $refused = self::refused_store((string) $post->post_type, $post_id)
                        ?? self::refused_post_capability('delete_post', $post)
                        ?? self::refused_by_integration($post);
                    if (null !== $refused) {
                        return $refused;
                    }
                }
            }
        }

        return null;
    }

    /** Snapshot types whose undo trashes or deletes the posts they created. */
    private const POST_CREATION_TYPES = [ 'page_build', 'media_import', 'wc_product_create', Post_Creation_Snapshot::OBJECT_TYPE ];

    /**
     * The posts a creation snapshot's undo removes.
     *
     * @param array<array-key, mixed> $snapshot
     * @return list<int>
     */
    private static function created_post_ids(array $snapshot): array
    {
        $ids = Post_Creation_Snapshot::OBJECT_TYPE === ($snapshot['object_type'] ?? '')
            ? Post_Creation_Snapshot::post_ids($snapshot)
            : [ $snapshot['object_id'] ?? 0 ];
        if (Page_Build_Undo::TYPE === ($snapshot['object_type'] ?? '')) {
            $ids = array_merge($ids, Page_Build_Undo::media_ids($snapshot));
        }
        return array_values(array_map(static fn (mixed $id): int => self::int_of($id), $ids));
    }

    /**
     * The capability half of refused_post():
     * why the current user may not write back the posts this snapshot
     * covers, or null. edit_post for an edit (the type's edit_posts or
     * edit_others_posts for a post that is gone), delete_post for each
     * post a creation made. No current user is not refused, as there.
     *
     * @param array<array-key, mixed> $snapshot
     */
    private static function post_capability_refusal(array $snapshot): ?string
    {
        if (0 === get_current_user_id()) {
            return null;
        }
        $type = self::str_of($snapshot['object_type'] ?? '');
        if ('post' === $type) {
            $post_id = self::int_of($snapshot['object_id'] ?? 0);
            $post    = $post_id > 0 ? get_post($post_id) : null;
            if ($post instanceof \WP_Post) {
                return self::refused_post_capability('edit_post', $post);
            }
            $row    = self::map_of(self::map_of($snapshot['data'] ?? [])['post'] ?? []);
            $object = get_post_type_object(self::str_of($row['post_type'] ?? ''));
            if (! $object instanceof \WP_Post_Type) {
                return current_user_can('manage_options') ? null : sprintf('post %d is of a type that is no longer registered.', $post_id);
            }
            $mine       = self::int_of($row['post_author'] ?? 0) === get_current_user_id();
            $capability = self::str_of($mine ? $object->cap->edit_posts : $object->cap->edit_others_posts);
            return current_user_can($capability) ? null : sprintf('you cannot edit post %d.', $post_id);
        }
        if (in_array($type, self::POST_CREATION_TYPES, true)) {
            foreach (self::created_post_ids($snapshot) as $post_id) {
                $post    = $post_id > 0 ? get_post($post_id) : null;
                $refused = $post instanceof \WP_Post ? self::refused_post_capability('delete_post', $post) : null;
                if (null !== $refused) {
                    return $refused;
                }
            }
        }
        return null;
    }

    /**
     * Lets an integration refuse a restore that would write a post it guards
     * (wpmcp_rollback_post_refusal): the filter gets null and the post, and
     * returns a reason string to refuse. A synced pattern other people's
     * posts place is guarded this way.
     */
    private static function refused_by_integration(\WP_Post $post): ?string
    {
        $why = apply_filters('wpmcp_rollback_post_refusal', null, $post);
        return is_string($why) && '' !== $why ? $why : null;
    }

    /**
     * Why a restore may not write a post of one of WPMCP's private stores
     * (issue #517): agent memory entries and chat conversations are never
     * written by the generic tools, so a snapshot of one, taken before that
     * rule existed, must not put an entry back either. Restoring an agent
     * memory entry would otherwise re-publish it without the administrator's
     * approval.
     */
    private static function refused_store(string $post_type, int $post_id): ?string
    {
        if ('' === $post_type || Content_Guard::is_agent_readable_post_type($post_type)) {
            return null;
        }
        $why = Content_Guard::store_refusal($post_type);
        return sprintf('post %d belongs to a WPMCP internal store.', $post_id) . (null === $why ? '' : ' ' . $why);
    }

    /** Core meta capabilities that need an object ID, so are not re-mapped without one. */
    private const OBJECT_META_CAPS = [
        'edit_post', 'delete_post', 'read_post', 'publish_post', 'edit_page', 'delete_page', 'read_page',
        'edit_user', 'delete_user', 'remove_user', 'promote_user', 'edit_comment', 'edit_term', 'delete_term',
        'assign_term', 'add_post_meta', 'edit_post_meta', 'delete_post_meta', 'edit_block_binding',
    ];

    /**
     * Whether the current user holds $capability (edit_post or delete_post)
     * for a post. A post type registered without map_meta_cap can name a
     * meta capability as its edit_post: core's custom_css type maps
     * edit_post to edit_css, which map_meta_cap() returns as is and
     * current_user_can() then checks as a primitive no role holds, so
     * nobody could undo an add-custom-css write (issue #726). Only when the
     * mapping lands on such a meta capability is each mapped capability
     * asked again, through current_user_can(), so it resolves the way the
     * write itself was checked (edit_css onto unfiltered_html, or
     * do_not_allow). A mapping onto primitives was already answered by the
     * first check and is never asked twice. A meta capability that needs an
     * object ID is never asked again without one.
     */
    private static function user_can_post(string $capability, int $post_id): bool
    {
        if (current_user_can($capability, $post_id)) {
            return true;
        }
        $user_id = get_current_user_id();
        $caps    = map_meta_cap($capability, $user_id, $post_id);
        $nested  = false;
        foreach ($caps as $cap) {
            if (! in_array($cap, self::OBJECT_META_CAPS, true) && [ $cap ] !== map_meta_cap($cap, $user_id)) {
                $nested = true;
                break;
            }
        }
        if (! $nested) {
            return false;
        }
        foreach ($caps as $cap) {
            if (! current_user_can($cap)) {
                return false;
            }
        }
        return true;
    }

    private static function refused_post_capability(string $capability, \WP_Post $post): ?string
    {
        if (! post_type_exists((string) $post->post_type)) {
            return current_user_can('manage_options') ? null : sprintf('post %d is of a type that is no longer registered.', (int) $post->ID);
        }
        if (self::user_can_post($capability, (int) $post->ID)) {
            return null;
        }
        return sprintf('you cannot %s post %d.', 'delete_post' === $capability ? 'delete' : 'edit', (int) $post->ID);
    }

    /**
     * Apply a snapshot on behalf of the current user. A post snapshot keeps
     * the post's comments for a force-delete undo, and those rows hold each
     * commenter's email, IP and user agent. Refusing the restore would take
     * away an author's undo of their own post, so a caller without
     * moderate_comments gets the post and its comments with those fields
     * blank instead (issue #362); a moderator gets the exact rows.
     */
    private static function apply_for_caller(array $snapshot): void
    {
        self::$blank_commenter_data = ! current_user_can('moderate_comments');
        try {
            self::apply_snapshot($snapshot);
        } finally {
            self::$blank_commenter_data = false;
        }
    }

    /**
     * Post types whose snapshots hold personal data, mapped to the capability
     * a caller must hold to restore one.
     *
     * Deleting a form submission is snapshotted so it can be undone, which
     * means a verbatim plaintext copy of the submission (name, email, remote
     * IP, message body) sits in wpmcp_snapshots until it is pruned. The forms
     * adapters gate reading and deleting a submission behind an
     * administrator-only capability, but wpmcp/rollback-operation and
     * wpmcp/rollback-session are registered at edit_posts, so without this the
     * gate is one-way: anyone who can edit posts could resurrect a submission
     * they are not allowed to read. Keyed on the snapshotted post type rather
     * than on the adapter, because the snapshot outlives the adapter call and
     * every entry-bearing adapter needs the same protection.
     *
     * @return array<string, string> post type => required capability
     */
    private static function pii_snapshot_capabilities(): array
    {
        return (array) apply_filters('wpmcp_pii_snapshot_capabilities', [
            // Contact Form 7 via Flamingo; edit_users is the cap Flamingo maps
            // every inbound-message capability to.
            'flamingo_inbound' => 'edit_users',
            'metform-entry'    => 'manage_options',
            // Ninja Forms submissions (issue #66): the adapter's status change
            // snapshots the whole nf_sub post, submitted values included.
            'nf_sub'           => 'manage_options',
        ]);
    }

    /**
     * The opening of a capability refusal: an option snapshot is a site
     * setting, everything else the list guards holds personal data.
     */
    private static function refusal_subject(array $snapshot, string $subject): string
    {
        $type = self::str_of($snapshot['object_type'] ?? '');
        if (in_array($type, [ 'option', 'option_set' ], true)) {
            return sprintf('%s is a site setting, and', $subject);
        }
        if ('user' === $type) {
            return sprintf('%s holds a user\'s profile and roles, and', $subject);
        }
        return in_array($type, self::PERSONAL_DATA_TYPES, true) || 1 === preg_match('/^wc_(order|subscription|booking|user_membership)/', $type)
            ? sprintf('%s holds personal data and', $subject)
            : '';
    }

    /** Snapshot types outside WooCommerce whose capability refusal says they hold personal data. */
    private const PERSONAL_DATA_TYPES = [ 'post', 'comment', 'crm_rows', 'amelia_rows', 'helpdesk_ticket', 'gamipress_user', 'buddypress_rows', 'bbpress_posts', 'db_cleanup', 'action_scheduler' ];

    /**
     * A capability refusal for $snapshot, opening with refusal_subject().
     *
     * @param array<array-key, mixed> $snapshot
     */
    private static function capability_message(array $snapshot, string $subject): string
    {
        $opening = self::refusal_subject($snapshot, $subject);
        return '' === $opening
            ? sprintf('undoing it requires %s.', self::restore_capability($snapshot))
            : sprintf('%s restoring it requires %s.', $opening, self::restore_capability($snapshot));
    }

    /**
     * What restoring this snapshot demands, worded for a refusal: the
     * capabilities, plus FunnelKit's own funnel access for a funnel.
     */
    private static function restore_capability(array $snapshot): string
    {
        $names  = array_map(static fn (array $cap): string => $cap[0], self::restore_capabilities($snapshot));
        $phrase = [] === $names ? '' : sprintf('the "%s" capability', implode('" and "', $names));
        if (self::is_funnelkit($snapshot)) {
            $phrase .= ('' === $phrase ? '' : ' and ') . 'FunnelKit\'s own permission to edit funnels';
        }
        return $phrase;
    }

    private static function is_funnelkit(array $snapshot): bool
    {
        return in_array($snapshot['object_type'] ?? '', [ FunnelKit_Funnel_Snapshot::TYPE, FunnelKit_Funnel_Snapshot::CREATE_TYPE, FunnelKit_Experiment_Snapshot::TYPE ], true);
    }

    /**
     * Every capability this snapshot demands, each as [capability, ...args]
     * for current_user_can(). Empty when the snapshot holds no PII.
     *
     * @return array<int, array<int, mixed>>
     */
    private static function restore_capabilities(array $snapshot): array
    {
        $type = $snapshot['object_type'] ?? '';
        // Order snapshots hold the customer's addresses and put a whole
        // order back (or trash one), so restoring one takes the capability
        // the order writes themselves require (issue #292). A subscription
        // snapshot is a whole order too (issue #658). A booking snapshot
        // holds a customer's booking and its order's status, and a booking
        // rules snapshot is store configuration (issue #659). A user
        // membership snapshot holds a customer's plan access (PR #573).
        if (in_array($type, [ Wc_Order_Snapshot::TYPE, Wc_Order_Snapshot::CREATE_TYPE, Wc_Subscription_Snapshot::TYPE, Wc_Booking_Snapshot::TYPE, Wc_Booking_Snapshot::CREATE_TYPE, Wc_Booking_Snapshot::RULES_TYPE, Wc_User_Membership_Snapshot::TYPE, Wc_User_Membership_Snapshot::CREATE_TYPE ], true)) {
            return [ [ 'manage_woocommerce' ] ];
        }
        // Shipping zone and webhook snapshots are store configuration, and a
        // webhook snapshot holds its signing secret, so restoring either takes
        // the capability their writes require (issue #292).
        if (in_array($type, [ Wc_Shipping_Zone_Snapshot::TYPE, Wc_Shipping_Zone_Snapshot::CREATE_TYPE, Wc_Webhook_Snapshot::TYPE, Wc_Webhook_Snapshot::CREATE_TYPE ], true)) {
            return [ [ 'manage_woocommerce' ] ];
        }
        // A FunnelKit funnel's snapshot puts back its row, its meta and its
        // step posts (checkout products and prices included), and every
        // funnel write takes manage_woocommerce, so restoring one takes it
        // too (issue #500), and FunnelKit's own access check as well, which
        // may_restore() asks (issue #551). An A/B experiment snapshot is the
        // experiment's row and its control step's run state, and its start
        // and stop take the same (issue #1627).
        if (in_array($type, [ FunnelKit_Funnel_Snapshot::TYPE, FunnelKit_Funnel_Snapshot::CREATE_TYPE, FunnelKit_Experiment_Snapshot::TYPE ], true)) {
            return [ [ 'manage_woocommerce' ] ];
        }
        // BuddyPress rows hold group memberships, activity content and
        // profile field definitions, and every BuddyPress write takes
        // manage_options, so restoring one takes it too (issue #354).
        if ('buddypress_rows' === $type) {
            return [ [ 'manage_options' ] ];
        }
        // A Code Snippets row is PHP source, and every Code Snippets write
        // takes manage_options, so restoring one takes it too.
        if (Code_Snippet_Snapshot::TYPE === $type) {
            return [ [ 'manage_options' ] ];
        }

        // A bbPress image puts back forum, topic and reply rows, their meta
        // and their authors' counts; restoring one takes the capability the
        // write took (bbPress's moderate, publish_topics or publish_replies),
        // recorded with it.
        if (BbPress_Posts_Snapshot::TYPE === $type) {
            $declared = $snapshot['data']['restore_capability'] ?? null;
            return [ [ is_string($declared) && '' !== $declared ? $declared : 'manage_options' ] ];
        }
        // FluentCRM and MailPoet rows are contacts' personal data and their
        // subscription consent (issue #477); restoring one takes the
        // plugin's own permission, which Crm_Rows_Snapshot::restore()
        // checks. MailPoet's are WordPress capabilities, named here too.
        // A help desk ticket image holds the customer's messages (issue
        // #708); restoring one takes the plugin's own ticket permission,
        // which Helpdesk_Ticket_Snapshot::restore() checks, on top of this.
        if (Helpdesk_Ticket_Snapshot::TYPE === $type) {
            return [ [ Helpdesk_Ticket_Snapshot::capability((string) ($snapshot['data']['kind'] ?? '')) ] ];
        }
        // A queued action's args can hold personal data (issue #702); the
        // cancel took manage_options, so its undo does.
        if (Action_Scheduler_Snapshot::TYPE === $type) {
            return [ [ 'manage_options' ] ];
        }
        // A user's GamiPress state (issue #833): restoring it takes the
        // capability GamiPress's manager screens default to.
        if (Gamipress_User_Snapshot::TYPE === $type) {
            return [ [ Gamipress_User_Snapshot::capability() ] ];
        }
        // FunnelKit Automations contact tags and lists and automation
        // statuses (issue #831): FunnelKit's own access check, which
        // FunnelKit_Automations_Snapshot::restore() asks, is manage_options
        // by default.
        if (FunnelKit_Automations_Snapshot::TYPE === $type) {
            return [ [ 'manage_options' ] ];
        }
        // A SureCart product or coupon is store data in SureCart's cloud
        // (issue #665); every SureCart write takes manage_options, so its
        // undo does too.
        if (SureCart_Snapshot::TYPE === $type) {
            return [ [ 'manage_options' ] ];
        }
        if ('crm_rows' === $type) {
            $kind = (string) ($snapshot['data']['kind'] ?? '');
            if ('mailpoet' === Crm_Rows_Snapshot::plugin($kind)) {
                return [ [ Crm_Rows_Snapshot::mailpoet_capability($kind) ] ];
            }
            return [ [ 'edit_posts' ] ];
        }
        // Amelia rows are customers' personal data and bookings (issue
        // #499); restoring one takes Amelia's own write capability for what
        // it covers, the one the write itself took.
        if ('amelia_rows' === $type) {
            $capability = Amelia_Rows_Snapshot::capability((string) ($snapshot['data']['kind'] ?? ''));
            return [ [ '' !== $capability ? $capability : 'manage_options' ] ];
        }
        // A database cleanup's rows are raw core table rows (comments with
        // their authors' emails and IPs, user meta), and the cleanup takes
        // manage_options, so restoring one takes it too (issue #414).
        if ('db_cleanup' === $type) {
            return [ [ 'manage_options' ] ];
        }
        // An option snapshot names the capability its restore needs, the one
        // its write took: a payment gateway's settings option holds the
        // gateway's credentials (issue #292), and a store setting takes
        // manage_woocommerce (issue #502). Restoring an option rewrites a
        // site-wide setting while the rollback tools sit at edit_posts, so a
        // snapshot that declares nothing takes manage_options: a writer
        // that forgets to declare fails closed, never open. As in
        // refused_post(), a restore with no current user is made on no
        // one's behalf (cron, a tool's own compensation) and is not asked.
        if (in_array($type, [ 'option', 'option_set' ], true)) {
            if (0 === get_current_user_id()) {
                return [];
            }
            $declared = $snapshot['data']['restore_capability'] ?? null;
            $caps     = [ [ is_string($declared) && '' !== $declared ? $declared : 'manage_options' ] ];
            // A network plugin write also put back active_sitewide_plugins
            // (issue #557), which only a network admin may change.
            if (is_array($snapshot['data']['network_plugins'] ?? null)) {
                $caps[] = [ 'manage_network_plugins' ];
            }
            return $caps;
        }
        // A comment snapshot holds the whole comment row, author email and
        // IP included, so restoring one takes moderate_comments, the
        // capability that reading those fields takes (issue #348). A product
        // review also takes what the review ops take: edit_product for the
        // review's product.
        if ('comment' === $type) {
            $caps    = [ [ 'moderate_comments' ] ];
            $product = self::review_product($snapshot);
            if (null !== $product) {
                $caps[] = $product > 0 ? [ 'edit_product', $product ] : [ 'edit_products' ];
            }
            return $caps;
        }
        // A block theme template, template part or navigation menu renders
        // on every page, and core gates editing them at edit_theme_options,
        // so restoring one takes it too (issue #378), whatever capability the
        // rollback tool itself is registered at.
        if (Site_Template_Snapshot::TYPE === $type) {
            return [ [ 'edit_theme_options' ] ];
        }
        // Undoing a core file reinstall rewrites WordPress core, which core
        // itself gates at update_core, so restoring one takes it too (#382).
        if (Core_Files_Snapshot::TYPE === $type) {
            return [ [ 'update_core' ] ];
        }
        // Undoing write-file, edit-file or delete-file rewrites a file in the
        // install, so it takes what those tools take: manage_options and
        // edit_files (which DISALLOW_FILE_EDIT denies to everyone), not the
        // rollback tools' edit_posts (issue #602).
        if (File_Write_Snapshot::TYPE === $type) {
            return [ [ 'manage_options' ], [ 'edit_files' ] ];
        }
        // Undoing create-menu deletes a menu, which core gates at
        // edit_theme_options like create-menu itself (issue #598).
        if (Menu_Creation_Snapshot::OBJECT_TYPE === $type) {
            return [ [ 'edit_theme_options' ] ];
        }
        // Undoing create-user deletes a user, which wp-admin gates at
        // delete_users, not create-user's create_users (issue #598).
        if (User_Creation_Snapshot::OBJECT_TYPE === $type) {
            return [ [ 'delete_users' ] ];
        }
        if ('post' !== $type) {
            return self::named_restore_capabilities(self::str_of($type), $snapshot);
        }
        $post_type = (string) ($snapshot['data']['post']['post_type'] ?? '');
        if (in_array($post_type, [ 'wp_template', 'wp_template_part', 'wp_navigation' ], true)) {
            return [ [ 'edit_theme_options' ] ];
        }
        $capability = self::pii_snapshot_capabilities()[ $post_type ] ?? null;
        return null === $capability ? [] : [ [ $capability ] ];
    }

    /**
     * What undoing each remaining type takes:
     * the capability making the change takes, for the current user, on that
     * object. A type named nowhere takes manage_options, so a type added
     * later without a rule here fails closed, never open. Like an option
     * snapshot, a restore with no current user is made on no one's behalf
     * (cron, a tool's own compensation) and is not asked.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<int, array<int, mixed>>
     */
    private static function named_restore_capabilities(string $type, array $snapshot): array
    {
        if (0 === get_current_user_id()) {
            return [];
        }
        $data = self::map_of($snapshot['data'] ?? []);
        switch ($type) {
            case 'user':
                return self::user_restore_capabilities($snapshot);
            // The undo of update-order-status, at that tool's capability.
            case 'wc_order':
                return [ [ 'edit_shop_orders' ] ];
            // Already asked again by each type's own restore.
            case 'db_rows':
            case 'redirect':
            case 'redirection_item':
            case 'php_snippet':
                return [ [ 'manage_options' ] ];
            case 'term':
                return [ [ 'manage_categories' ] ];
            case 'wc_tax_rate':
            case Wc_Tax_Rate_Creation_Snapshot::OBJECT_TYPE:
                return [ [ 'manage_woocommerce' ] ];
            case 'yoast_term_seo':
                return self::term_capabilities(self::int_of($data['term_id'] ?? 0));
            case 'aioseo_row':
                $id   = self::int_of($data['id'] ?? 0);
                $kind = self::str_of($data['kind'] ?? '');
                if ('term' === $kind) {
                    return self::term_capabilities($id);
                }
                return 'post' === $kind && $id > 0 && get_post($id) instanceof \WP_Post ? [ [ 'edit_post', $id ] ] : [ [ 'manage_options' ] ];
            // Undoing create-comment trashes the comment, which takes
            // edit_comment, as trashing it in wp-admin does.
            case Comment_Creation_Snapshot::OBJECT_TYPE:
                $comment = self::int_of($snapshot['object_id'] ?? 0);
                return $comment > 0 && get_comment($comment) instanceof \WP_Comment ? [ [ 'edit_comment', $comment ] ] : [];
            // Each post the creation made is asked delete_post by
            // post_capability_refusal(), and every plugin table kind is
            // asked its own capability by Plugin_Table_Rows_Snapshot.
            case 'page_build':
            case 'media_import':
            case 'wc_product_create':
            case Post_Creation_Snapshot::OBJECT_TYPE:
            case 'plugin_table_rows':
                return [];
            // Elementor's own class capability, or manage_options on a
            // site that has not run Elementor's capability migration, as
            // the global classes writes take.
            case 'elementor_global_classes':
                return current_user_can('elementor_global_classes_update_class') ? [ [ 'elementor_global_classes_update_class' ] ] : [ [ 'manage_options' ] ];
            case 'elementor_global_variables':
                return [ [ 'manage_options' ] ];
            // The scaffolder's own capability (a network admin's on a network).
            case 'theme_scaffold':
                return [ [ 'edit_themes' ] ];
            // Putting back an earlier copy of a package is an update, and
            // removing one an install made is that install's undo. Core
            // maps all four to super admins on a network.
            case 'package_install':
                $kind = self::str_of($data['type'] ?? '');
                if (! in_array($kind, [ 'plugin', 'theme' ], true)) {
                    return [ [ 'manage_options' ] ];
                }
                $existed = in_array($data['existed'] ?? false, [ true, 1, '1' ], true);
                return [ [ ($existed ? 'update_' : 'install_') . $kind . 's' ] ];
            case 'acf_structure':
            case 'acf_options':
                $capability = function_exists('acf_get_setting') ? self::str_of(acf_get_setting('capability')) : '';
                return [ [ '' === $capability ? 'manage_options' : $capability ] ];
        }
        // A module type takes the capability its #[Snapshot_Type] declares.
        return [ [ Module_Snapshots::capability($type) ?? 'manage_options' ] ];
    }

    /**
     * edit_term on a term that exists, else manage_categories.
     *
     * @return array<int, array<int, mixed>>
     */
    private static function term_capabilities(int $term_id): array
    {
        return $term_id > 0 && get_term($term_id) instanceof \WP_Term ? [ [ 'edit_term', $term_id ] ] : [ [ 'manage_categories' ] ];
    }

    /**
     * What undoing a user snapshot takes: edit_user on that user, which on
     * a network only a network admin holds for anyone but themselves, since
     * usermeta is network-wide. The restore rewrites every usermeta key, so
     * when it would change the user's role on this site it also takes
     * promote_user, as changing a role does, and when it would change their
     * role on another site of the network, manage_network_users.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<int, array<int, mixed>>
     */
    private static function user_restore_capabilities(array $snapshot): array
    {
        $user_id = self::int_of($snapshot['object_id'] ?? 0);
        if ($user_id <= 0 || false === get_userdata($user_id)) {
            return [ [ 'edit_users' ] ];
        }
        $caps = [ [ 'edit_user', $user_id ] ];
        [$here, $elsewhere] = self::changed_role_keys($user_id, self::map_of(self::map_of($snapshot['data'] ?? [])['meta'] ?? []));
        if ($here) {
            $caps[] = [ 'promote_user', $user_id ];
        }
        if ($elsewhere) {
            $caps[] = [ 'manage_network_users' ];
        }
        return $caps;
    }

    /**
     * Whether restoring $captured usermeta over a user's current usermeta
     * would change their role keys (capabilities or user_level) on this
     * site, and on any other site of the network.
     *
     * @param array<array-key, mixed> $captured usermeta as get_user_meta() returns it: key => raw values
     * @return array{0: bool, 1: bool}
     */
    private static function changed_role_keys(int $user_id, array $captured): array
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            return [ false, false ];
        }
        $current = self::map_of(get_user_meta($user_id));
        $pattern = '/^' . preg_quote($db->base_prefix, '/') . '(\d+_)?(capabilities|user_level)$/';
        $local   = [ $db->get_blog_prefix() . 'capabilities', $db->get_blog_prefix() . 'user_level' ];
        $here    = false;
        $other   = false;
        foreach (array_unique(array_merge(array_keys($captured), array_keys($current))) as $key) {
            $key = (string) $key;
            if (1 !== preg_match($pattern, $key)) {
                continue;
            }
            if (self::role_values($captured[ $key ] ?? []) === self::role_values($current[ $key ] ?? [])) {
                continue;
            }
            if (! is_multisite() || in_array($key, $local, true)) {
                $here = true;
            } else {
                $other = true;
            }
        }
        return [ $here, $other ];
    }

    /**
     * One usermeta key's raw values, unserialized, each role map in key
     * order, so the same role read back in another order compares equal.
     *
     * @return list<mixed>
     */
    private static function role_values(mixed $raw): array
    {
        $out = [];
        foreach (self::map_of($raw) as $value) {
            $value = is_string($value) ? maybe_unserialize($value) : $value;
            if (is_array($value)) {
                ksort($value);
            }
            $out[] = $value;
        }
        return $out;
    }

    /**
     * The product a comment snapshot's review belongs to: its id, 0 when the
     * row is a review whose product is gone, or null when it is no review.
     */
    private static function review_product(array $snapshot): ?int
    {
        $row = $snapshot['data']['comment'] ?? null;
        if (! is_array($row)) {
            return null;
        }
        $post_id = (int) ($row['comment_post_ID'] ?? 0);
        if ($post_id > 0 && 'product' === get_post_type($post_id)) {
            return $post_id;
        }
        return 'review' === ($row['comment_type'] ?? '') ? 0 : null;
    }

    /**
     * Whether the CURRENT user may restore this snapshot. Only the two
     * agent-facing entry points below consult it: Safe_Mutation's own unwind
     * of a mutation that threw is an internal integrity operation, already
     * behind the op's capability, and must never be blocked half way through.
     */
    private static function may_restore(array $snapshot): bool
    {
        foreach (self::restore_capabilities($snapshot) as $capability) {
            if (! current_user_can(...$capability)) {
                return false;
            }
        }
        // Every FunnelKit write also passes FunnelKit's own funnel access
        // check (manage_options by default), so a store manager FunnelKit
        // refuses cannot delete or revert a funnel by undoing someone
        // else's write either (issue #551).
        if (self::is_funnelkit($snapshot) && ! FunnelKit_Funnel_Snapshot::current_user_may_edit_funnels()) {
            return false;
        }
        return true;
    }

    /**
     * Undo every operation of one session.
     *
     * A named session is one run, and snapshot pruning keeps or drops it
     * whole (issue #439). Once any of its undo points has been pruned, what
     * is left would undo only part of the run, so the rollback is refused
     * with the reason instead, however long ago it was pruned (issue #442).
     * A named session with no undo points that was never pruned is reported
     * as unknown in a warning rather than as an empty success. The
     * catch-all 'default' session is a stream of unrelated single writes
     * pruned row by row, so it is never refused.
     *
     * A named session belongs to the user who started it (issue #450).
     * Below manage_options a caller may roll back only their own sessions:
     * another user's, or one started with no user and so owned by no one,
     * is refused with the reason before anything is restored. Every
     * operation left to undo, in any session, the shared 'default' one
     * included, is then authorized for the current user: one made by
     * someone they may not undo for, or one whose
     * undo takes a capability they lack, refuses the whole session.
     *
     * @throws Mutation_Failed    When a named session's undo points were pruned.
     * @throws Post_Write_Refused When it belongs to another user, or holds an
     *                            operation the caller may not undo.
     * @throws Post_Locked        When another user is editing a post it changed.
     * @api pro
     */
    public static function restore_session(string $session_id, string $mode = Rollback_Conflicts::STRICT, string $approval_id = ''): int
    {
        // Every object the session restores is locked, in one deterministic
        // order, while conflicts are rechecked and the session is undone
        // (wpmcp-pro#225, Object_Lock). So is the session itself, so a site
        // manager deleting old undo points leaves it alone (wpmcp-pro#1172).
        return Object_Lock::hold(
            array_merge([ [ Object_Lock::SESSION, $session_id ] ], Object_Lock::objects_of_rows(Snapshot_Store::list_by_session($session_id))),
            static function () use ($session_id, $mode, $approval_id): int {
                try {
                    $count = self::restore_session_locked($session_id, $mode, $approval_id);
                    Undo_Recovery::settle();
                } catch (\Throwable $e) {
                    Undo_Recovery::settle();
                    $note = self::finish_force('session', $session_id, false) ? '' : self::take_failure_note();
                    if ('' !== $note) {
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text for the MCP response.
                        throw new Mutation_Failed($e->getMessage() . ' ' . $note, 0, $e);
                    }
                    throw $e;
                }
                self::finish_force('session', $session_id, true);
                return $count;
            }
        );
    }

    /**
     * Undo a whole run-plan run (issue #1134): every undo point its steps
     * created, newest first, as one undo. A plan run records its undo
     * points under its own session (MCP\Plan_Context), so this is the
     * session undo, with all its refusals (ownership, pruning, approval,
     * conflicts, edit locks), plus what happened to each operation, so a
     * partial undo is never silent: "restored", "already_undone" (undone
     * before, by its own Restore or rollback-operation, so not applied
     * again) or "not_restored" (left as it was: skipped as changed since in
     * non_conflicting mode, or not applied). A plan that failed at a step
     * has undo points only for the steps that completed, so only those are
     * undone.
     *
     * @return array{plan_run: string, restored_count: int, operations: list<array{operation_id: string, tool_name: string, object_type: string, object_id: int, status: string}>}
     * @throws Mutation_Failed When $run is not a plan run id, or as restore_session().
     * @api pro
     */
    public static function restore_plan_run(string $run, string $mode = Rollback_Conflicts::STRICT, string $approval_id = ''): array
    {
        if (! \WPMCP\MCP\Plan_Context::is_run($run)) {
            throw new Mutation_Failed(sprintf('"%s" is not a plan run id. Nothing was restored.', esc_html($run)));
        }
        $undone_before = [];
        foreach (self::plan_rows($run) as $row) {
            $undone_before[ self::str_of($row['operation_id'] ?? '') ] = null !== Snapshot_Store::rolled_back_at($row);
        }

        $count = self::restore_session($run, $mode, $approval_id);

        $operations = [];
        foreach (self::plan_rows($run) as $row) { // newest first: the order they were undone in
            $id           = self::str_of($row['operation_id'] ?? '');
            $object_id    = $row['object_id'] ?? 0;
            $operations[] = [
                'operation_id' => $id,
                'tool_name'    => self::str_of($row['tool_name'] ?? ''),
                'object_type'  => self::str_of($row['object_type'] ?? ''),
                'object_id'    => is_numeric($object_id) ? (int) $object_id : 0,
                'status'       => ($undone_before[ $id ] ?? false) ? 'already_undone' : (null !== Snapshot_Store::rolled_back_at($row) ? 'restored' : 'not_restored'),
            ];
        }

        return [ 'plan_run' => $run, 'restored_count' => $count, 'operations' => $operations ];
    }

    /**
     * A plan run's ledger rows, newest first.
     *
     * @return list<array<mixed>>
     */
    private static function plan_rows(string $run): array
    {
        return array_values(array_filter(Snapshot_Store::list_by_session($run), 'is_array'));
    }

    /** restore_session() with the locks of its objects held. */
    private static function restore_session_locked(string $session_id, string $mode, string $approval_id): int
    {
        self::$recovery  = null;
        self::$force_via = '';
        self::$force_approval_id = '';
        self::$legacy_targets = [];
        self::$failure_note   = '';
        self::$outcome        = [];
        self::$rows_restored  = 0;
        self::$rows_live      = 0;
        self::$warnings = [];
        self::$trashed  = [];
        self::$imported_media = null;
        self::$refusal  = null;
        self::$skipped  = [];
        self::ensure_ledger_schema();
        // Every whole-session refusal before anything is written is decided
        // by session_decision(), which the preview shares (wpmcp-pro#311);
        // the lock recheck runs inside it, where it always ran.
        $decision = self::session_decision(
            $session_id,
            $mode,
            static function (array $live) use ($session_id): ?\Throwable {
                $unlocked = self::unlocked_objects($live);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                return [] === $unlocked ? null : new Rollback_Conflict(self::set_changed(sprintf('Session "%s"', $session_id), $unlocked));
            }
        );
        if (null !== $decision['refusal']) {
            throw $decision['refusal']['exception'];
        }
        $rows    = $decision['rows']; // newest first
        $count   = 0;
        $live    = $decision['live'];
        $entries = $decision['entries'];
        // Undo points already undone are never applied again (issue #593).
        // Only the rest are checked and undone below; the undone ones still
        // take part in the whole-object grouping of pass 2, so the session
        // still lands on its pre-session state.
        $undone_count    = count($rows) - count($live);
        self::$rows_live = count($live);
        $restore_keys    = Rollback_Conflicts::restore_keys($entries);
        // force: approval (or the explicit capability) first, then a
        // verified recovery snapshot of every object it overwrites
        // (wpmcp-pro#225, Rollback_Approval), also for undo points without
        // a fingerprint.
        if (([] !== Rollback_Conflicts::conflicts($entries) || [] !== Rollback_Conflicts::unverifiable($entries)) && Rollback_Conflicts::FORCE === $mode) {
            $refused = self::begin_force('session', $session_id, $rows, $entries, $approval_id, sprintf('Session "%s"', $session_id), sprintf('Undoing session "%s"', $session_id));
            if (null !== $refused) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                throw new Rollback_Conflict($refused);
            }
            $entries = [];
        }
        // non_conflicting: the conflicting objects' rows leave the unwind and
        // stay live; everything else is undone as usual (wpmcp-pro#225).
        // Undo points without a fingerprint are skipped the same way, the
        // object's whole chain with them, and listed (#293).
        if ([] !== Rollback_Conflicts::conflicts($entries) || [] !== Rollback_Conflicts::unverifiable($entries)) {
            self::$skipped = array_merge(Rollback_Conflicts::conflicts($entries), Rollback_Conflicts::unverifiable($entries));
            $rows          = self::rows_left($rows, $entries);
            $live          = self::live_of($rows);
            $undone_count  = count($rows) - count($live);
            if ([] !== Rollback_Conflicts::conflicts($entries)) {
                self::warn(Rollback_Conflicts::skipped_note(sprintf('Session "%s"', $session_id), $entries, [] !== $live));
            }
            if ([] !== Rollback_Conflicts::unverifiable($entries)) {
                self::warn(Rollback_Conflicts::legacy_skipped_note(sprintf('Session "%s"', $session_id), $entries));
            }
            if ([] === $live) {
                return 0;
            }
        }

        self::$not_checked = Rollback_Conflicts::not_checked($entries);

        // The theme options a session puts back must leave a sound template
        // and stylesheet pair, or nothing is restored (issue #869).
        $theme_refusal = self::session_theme_refusal($session_id, $live);
        if (null !== $theme_refusal) {
            throw $theme_refusal;
        }

        // No rows left: either the run was pruned long enough ago to have
        // left the exact per-session counts (issue #442), or nothing was ever
        // recorded under this id. The two must not both read as "0 restored".
        // A pruned one was refused by session_decision().
        if ([] === $rows && ! Snapshot_Store::is_loose_session($session_id)) {
            self::warn(sprintf(
                'No undo points exist for session "%s", and none were ever pruned: no change was recorded under that id, so there is nothing to undo. Check the session_id.',
                $session_id
            ));
            return 0;
        }

        // Every undo point left was already undone: say so rather than
        // return a bare 0 (issue #593).
        if ([] !== $rows && [] === $live) {
            self::warn(sprintf(
                'Session "%s" was already undone: all %d of its undo points were rolled back before, so nothing was changed. Undoing them again would overwrite every change made since.',
                $session_id,
                count($rows)
            ));
            return 0;
        }
        if ($undone_count > 0) {
            self::warn(sprintf(
                'Session "%s": %d of its undo points were already undone and were skipped; only the other %d were rolled back.',
                $session_id,
                $undone_count,
                count($live)
            ));
        }

        self::warn_if(self::pruned_start_note($session_id, $rows));

        Undo_Recovery::save($live, $entries);

        // Pass 1: db_rows snapshots, applied NEWEST-first, every one of them.
        // Unlike the whole-object snapshots below, a db_rows snapshot covers
        // only the rows its WHERE matched, so two operations in one session
        // can capture PARTIALLY overlapping row sets. "Oldest snapshot per
        // object" dedup is only correct when each snapshot captures the whole
        // object; for partial captures the only correct unwind is to undo
        // each operation in reverse chronological order, letting older
        // before-images overwrite newer ones where they overlap.
        $legacy        = [];
        $created_terms = [];
        foreach ($rows as $r) {
            $row_id  = (int) $r['id'];
            $is_live = null === Snapshot_Store::rolled_back_at($r);
            try {
                $snapshot = Snapshot::unserialize($r['before_blob']);
            } catch (\RuntimeException $e) {
                // One corrupt row must not abort the unwind of every other
                // operation in the session - but it must be visible: the row
                // is reported, skipped, and NOT counted as restored.
                if ($is_live) {
                    self::warn(sprintf('operation %s skipped: %s', $r['operation_id'], $e->getMessage()));
                }
                continue;
            }
            // An already undone row is never applied in this pass. A whole
            // object one still goes on to pass 2, only to hold its place as
            // the object's oldest state there (issue #593).
            if (! $is_live) {
                if (! self::is_session_reverse_snapshot($snapshot)) {
                    unset($snapshot['data']['compiled_widget_entry']);
                    $legacy[] = [ 'snapshot' => $snapshot, 'id' => $row_id, 'live' => false ];
                }
                continue;
            }
            // Terms any write of the session created are removed after the
            // whole unwind, from every row, the deduplicated ones included
            // (issue #588).
            $created_terms = array_merge($created_terms, Term_Restore::take_created($snapshot));
            // An acf_options snapshot is partial in the same way: it covers
            // the rows under the field names ONE write named, and two writes
            // to one options page can name overlapping sets.
            // And so is an option_set snapshot (classic widget writes): each
            // covers sidebars_widgets plus ONE widget type's option, so two
            // writes share sidebars_widgets but not the rest.
            // A Redirection redirect is unwound the same way: undoing its
            // create removes the row only while it still matches what the
            // create wrote (issue #334), so the session's later edits of that
            // row must be put back first, newest first, every one of them.
            // Shipping zones likewise (issue #338): undoing a zone create
            // deletes the zone only while its creation marker is intact, and
            // a later delete-zone in the session removed that marker, so the
            // session's whole-zone snapshots are put back first, newest first.
            // BuddyPress rows (issue #354) too: a create's undo removes the
            // group only while it still has the slug the create wrote.
            // CRM rows (issue #477) too: a contact's undo checks the status
            // the person left it in, so later edits go back first.
            // Every snapshot this pass applies goes through the capability
            // check first: option_set rows (classic widgets, issue #502) as
            // much as shipping zones, BuddyPress, CRM, Amelia and cleanup rows.
            if (! self::may_restore($snapshot)) {
                self::warn(sprintf(
                    'snapshot %s skipped: restoring it requires %s.',
                    self::object_identity($snapshot),
                    self::restore_capability($snapshot)
                ));
                continue;
            }
            // A BuddyPress group create is skipped, not counted, while the
            // group holds rows the create did not make (issue #489).
            if ('buddypress_rows' === $snapshot['object_type']) {
                $refused = BuddyPress_Rows_Snapshot::refusal($snapshot);
                if (null !== $refused) {
                    self::warn(sprintf('snapshot %s skipped: %s', self::object_identity($snapshot), $refused));
                    continue;
                }
            }
            // So is a bbPress create that later posts depend on.
            if (BbPress_Posts_Snapshot::TYPE === $snapshot['object_type']) {
                $refused = BbPress_Posts_Snapshot::refusal($snapshot);
                if (null !== $refused) {
                    self::warn(sprintf('snapshot %s skipped: %s', self::object_identity($snapshot), $refused));
                    continue;
                }
            }
            // A CRM send is skipped, not counted: mail cannot be unsent.
            if ('crm_rows' === $snapshot['object_type']) {
                $refused = Crm_Rows_Snapshot::refusal($snapshot);
                if (null !== $refused) {
                    self::warn(sprintf('snapshot %s skipped: %s', self::object_identity($snapshot), $refused));
                    continue;
                }
            }
            // So is an Amelia write that later bookings depend on (issue #499).
            if ('amelia_rows' === $snapshot['object_type']) {
                $refused = Amelia_Rows_Snapshot::refusal($snapshot);
                if (null !== $refused) {
                    self::warn(sprintf('snapshot %s skipped: %s', self::object_identity($snapshot), $refused));
                    continue;
                }
            }
            // Plugin table rows (Pods table storage, TranslatePress
            // dictionary rows, issue #299) too: each covers only the ids ONE
            // write named, and two writes can name overlapping sets.
            // A database cleanup (issue #414) too: each call's snapshot holds
            // only the rows that call deleted, one bounded batch of many.
            // Compiled-widget manifest changes (issue #72) are unwound the
            // same way, newest first, every one of them. A compile snapshot
            // holds ONE widget's entry and bytes, and a status or spec update
            // holds one widget's enabled flag, so several of them touch the
            // same widget in different ways; only a reverse-chronological
            // unwind lands on the pre-session manifest.
            if (self::is_session_reverse_snapshot($snapshot)) {
                if (self::claim_and_apply(self::scoped($snapshot, $restore_keys), [ $row_id ], false, 'operation ' . self::str_of($r['operation_id'] ?? ''))) {
                    $count++;
                }
                continue;
            }
            // A link of translations (wpmcp-pro#1180) likewise: an older undo
            // point of the same post, which pass 2 would restore in its
            // place, knows nothing of the group.
            if (is_array($snapshot['data'] ?? null) && is_array($snapshot['data'][ self::TRANSLATION_LINKS_KEY ] ?? null)) {
                try {
                    self::restore_translation_links($snapshot['data'][ self::TRANSLATION_LINKS_KEY ]);
                } catch (Mutation_Failed $e) {
                    self::warn(sprintf('operation %s skipped: %s', self::str_of($r['operation_id'] ?? ''), $e->getMessage()));
                    continue;
                }
                unset($snapshot['data'][ self::TRANSLATION_LINKS_KEY ]);
            }
            if (is_array($snapshot['data']['compiled_widget_entry'] ?? null)) {
                self::restore_compiled_widget_entry($snapshot['data']['compiled_widget_entry']);
                // The post half still goes through the oldest-first pass.
                unset($snapshot['data']['compiled_widget_entry']);
            }
            // A network plugin write's active_sitewide_plugins (issue #557)
            // likewise: unwound newest first, every one, so the network list
            // lands on its pre-session value even when the session's oldest
            // active_plugins snapshot was a site-only write that holds none.
            if (is_array($snapshot['data']['network_plugins'] ?? null)) {
                self::restore_network_plugins($snapshot['data']['network_plugins']);
                unset($snapshot['data']['network_plugins']);
            }
            $legacy[] = [ 'snapshot' => $snapshot, 'id' => $row_id, 'live' => true ];
        }

        // Pass 2: whole-object snapshots, oldest first, restoring the OLDEST
        // snapshot per object (its pre-session state). Runs after the
        // db_rows pass so that when both kinds touched the same underlying
        // rows, the exact whole-object restore wins.
        //
        // The rows are grouped per object first. A group whose rows were
        // all undone already is left alone (issue #593). Otherwise the
        // group's oldest snapshot is restored, even when that oldest row was
        // undone on its own: it is still the pre-session state, and
        // restoring a later row's before-image instead would bring back the
        // very change that was undone. Every live row of the group is then
        // recorded as undone.
        $legacy = array_reverse($legacy); // oldest first, so we can unwind to the earliest
        $groups = [];
        $owner  = [];
        foreach ($legacy as $entry) {
            $key = self::object_identity($entry['snapshot']);
            // A user the session created and then edited (wordpress-mcp#1909):
            // the edits are undone as the user's own group, and the creation
            // after them, so its refusal is asked about the account the
            // create left. A user that is gone already has nothing to put
            // back, so its creation row still stands for every later one.
            $created_user = User_Creation_Snapshot::OBJECT_TYPE === $entry['snapshot']['object_type'] ? self::int_of($entry['snapshot']['object_id']) : 0;
            if ($created_user > 0 && false !== get_userdata($created_user)) {
                $key = User_Creation_Snapshot::OBJECT_TYPE . ':' . $created_user;
            }
            // A status change of an order the session created belongs to the
            // creation (wordpress-mcp#1918), or it would bring the order back
            // out of the trash.
            if (Store_Parts::ORDER_STATUS === $entry['snapshot']['object_type']) {
                $order = Wc_Order_Snapshot::TYPE . ':' . self::int_of($entry['snapshot']['object_id']);
                $key   = Wc_Order_Snapshot::CREATE_TYPE === ($groups[ $order ]['snapshot']['object_type'] ?? '') ? $order : $key;
            }
            $group = $owner[ $key ] ?? $key;
            $known = isset($groups[ $group ]);
            if (! $known) {
                $groups[ $group ] = [ 'snapshot' => $entry['snapshot'], 'rep_live' => $entry['live'], 'live' => [], 'first' => [] ];
                $owner[ $key ]    = $group;
                // A creation row that covers several posts (duplicate-post
                // with include_children) claims every one of them, so a later
                // edit of a created child cannot bring it back out of the trash.
                if (Post_Creation_Snapshot::OBJECT_TYPE === $entry['snapshot']['object_type']) {
                    foreach (Post_Creation_Snapshot::post_ids($entry['snapshot']) as $created_id) {
                        $owner[ 'post:' . $created_id ] = $owner[ 'post:' . $created_id ] ?? $group;
                    }
                }
            }
            // A FunnelKit funnel's oldest snapshot is restored for the whole
            // session, so it takes on what every later write of the session
            // did to the funnel: the steps they added are removed too, and
            // the steps they removed come back (issue #554).
            if ($known && FunnelKit_Funnel_Snapshot::TYPE === $entry['snapshot']['object_type']) {
                $groups[ $group ]['snapshot'] = FunnelKit_Funnel_Snapshot::merge_effects($groups[ $group ]['snapshot'], $entry['snapshot']);
            }
            // A post the session created and then edited (issue #756): the
            // oldest later snapshot of each created post holds it as the
            // create left it, so it is put back first. Otherwise the create's
            // undo meets the edited post, and a published draft (its
            // post_date_gmt set) fails the identity check and stays live.
            // A page build-page created and the session then edited
            // (wpmcp-pro#326) likewise, so its undo meets the page as built.
            // A comment likewise, so the trash holds the text it was posted with.
            if (
                $known
                && in_array($groups[ $group ]['snapshot']['object_type'], [ Post_Creation_Snapshot::OBJECT_TYPE, Page_Build_Undo::TYPE, Comment_Creation_Snapshot::OBJECT_TYPE ], true)
                && $groups[ $group ]['snapshot']['object_type'] !== $entry['snapshot']['object_type']
                && ! isset($groups[ $group ]['first'][ $key ])
            ) {
                $groups[ $group ]['first'][ $key ] = $entry['snapshot'];
            }
            if ($entry['live']) {
                $groups[ $group ]['live'][] = $entry['id'];
            }
        }

        $groups = self::linked_newest_first($groups);

        // Posts the undo of a creation deletes below with their creation: a
        // menu item build-page placed, a step a funnel write added. The undo
        // of the session's edit of one must not bring it back.
        $deleted      = [];
        $note_deleted = static function (mixed $id) use (&$deleted): void {
            $deleted[] = is_numeric($id) ? 'post:' . (int) $id : '';
        };
        add_action('deleted_post', $note_deleted);
        $deferred     = [];
        $built_pages  = [];
        $imports      = [];
        $theme_groups = [];
        foreach ($groups as $key => $group) {
            if ([] === $group['live']) {
                continue;
            }
            $snapshot = $group['snapshot'];
            if ('post' === $snapshot['object_type'] && in_array($key, $deleted, true) && null === get_post(self::int_of($snapshot['object_id'] ?? 0))) {
                if (Snapshot_Store::claim_rows($group['live'])) {
                    Snapshot_Store::finish_rollback('', $group['live']);
                    $count               += count($group['live']);
                    self::$rows_restored += count($group['live']);
                }
                continue;
            }
            // As before #593, the later rows of a refused group still count
            // (they are deduped onto it) and only the refused row does not.
            // None of them is recorded as undone.
            $counted_if_refused = count($group['live']) - ($group['rep_live'] ? 1 : 0);
            // The snapshots put back before a creation's undo (issue #756)
            // pass the same checks as the creation row itself.
            foreach (array_merge([ $snapshot ], array_values($group['first'])) as $checked) {
                if (! self::may_restore($checked)) {
                    // One refused snapshot must not abort the rest of the unwind,
                    // but it must be visible and must NOT be counted as restored.
                    self::warn(sprintf('snapshot %s skipped: %s', $key, self::capability_message($checked, 'it')));
                    $count += $counted_if_refused;
                    continue 2;
                }
                $refused = self::refused_post($checked);
                if (null !== $refused) {
                    self::warn(sprintf('snapshot %s skipped: %s', $key, $refused));
                    $count += $counted_if_refused;
                    continue 2;
                }
            }
            // A created menu is undone after everything else, so the items
            // the session added to it are removed first (issue #598); its
            // refusal is asked then, once they are gone. A created tax rate
            // likewise, so the session's own edits of it are put back first
            // (issue #761), and a created user (wordpress-mcp#1909).
            if (in_array($snapshot['object_type'], [ Menu_Creation_Snapshot::OBJECT_TYPE, User_Creation_Snapshot::OBJECT_TYPE, Wc_Tax_Rate_Creation_Snapshot::OBJECT_TYPE ], true)) {
                $deferred[ $key ] = $group;
                continue;
            }
            $refused = self::creation_refusal($snapshot);
            if (null !== $refused) {
                self::warn(sprintf('snapshot %s skipped: %s', $key, $refused));
                $count += $counted_if_refused;
                continue;
            }
            // Files the session imported go after every post that used them,
            // and pages with files of their own after the posts and before
            // the files, or a use this undo takes away would keep the file
            // (wpmcp-pro#1186).
            if ('media_import' === $snapshot['object_type']) {
                $imports[ $key ] = $group;
                continue;
            }
            if (Page_Build_Undo::TYPE === $snapshot['object_type'] && [] !== Page_Build_Undo::media_ids($snapshot)) {
                $built_pages[ $key ] = $group;
                continue;
            }
            // A child-theme scaffold is undone LAST: its restore refuses to
            // delete the active theme, so the stylesheet/template options a
            // later switch-theme in the same session changed must be put back
            // first, or the session rollback would leave the scaffold behind.
            if ('theme_scaffold' === $snapshot['object_type']) {
                $deferred[ $key ] = $group;
                continue;
            }
            // The theme switch options are applied together, below.
            if (in_array($key, [ 'option:template', 'option:stylesheet' ], true)) {
                $theme_groups[ $key ] = $group;
                continue;
            }
            if (self::claim_and_apply(self::scoped($snapshot, $restore_keys), $group['live'], true, 'snapshot ' . $key, array_reverse(array_values($group['first'])))) {
                $count += count($group['live']);
            }
        }
        // A theme switch is one unit (issue #869, wpmcp-pro#293): the
        // session's template and stylesheet are claimed, applied and read
        // back together, and put back together if they do not hold.
        if ([] !== $theme_groups) {
            $ids = [];
            foreach ($theme_groups as $group) {
                $ids = array_merge($ids, $group['live']);
            }
            $applied = self::apply_theme_pair(array_values(array_map(static fn (array $g): array => $g['snapshot'], $theme_groups)), $ids, sprintf('Session "%s"', $session_id));
            if ('restored' === $applied) {
                $count               += count($ids);
                self::$rows_restored += count($ids);
            } elseif ('taken' === $applied) {
                self::warn(sprintf('Session "%s": its theme switch was undone by another request while this rollback ran; it was skipped.', $session_id));
            }
        }
        if ([] !== $built_pages || [] !== $imports) {
            $files = array_map(static fn (array $group): int => self::int_of($group['snapshot']['object_id'] ?? 0), array_values($imports));
            foreach ($built_pages as $group) {
                array_push($files, ...Page_Build_Undo::media_ids($group['snapshot']));
            }
            self::imported_media()->search(array_values(array_unique($files)));
        }
        // Newest first: a page can use a file an older page brought.
        foreach (array_reverse($built_pages, true) + $deferred + $imports as $key => $group) {
            $refused = self::creation_refusal($group['snapshot']);
            if (null !== $refused) {
                self::warn(sprintf('snapshot %s skipped: %s', $key, $refused));
                $count += count($group['live']) - ($group['rep_live'] ? 1 : 0);
                continue;
            }
            if (self::claim_and_apply($group['snapshot'], $group['live'], true, 'snapshot ' . $key, array_reverse(array_values($group['first'])))) {
                $count += count($group['live']);
            }
        }
        remove_action('deleted_post', $note_deleted);
        foreach (Term_Restore::remove_created($created_terms) as $warning) {
            self::warn($warning);
        }
        return $count;
    }

    /**
     * What an undo of a session that went on after its first undo points
     * were pruned has to say (wpmcp-pro#1178), or null. "May": the record of
     * long gone sessions can, rarely, name one that never was pruned.
     *
     * @param array<array-key, mixed> $rows The session's undo points.
     */
    private static function pruned_start_note(string $session_id, array $rows): ?string
    {
        if ([] === $rows || Snapshot_Store::is_loose_session($session_id) || ! Snapshot_Store::was_session_pruned($session_id)) {
            return null;
        }
        return sprintf('Session "%s" may have made earlier changes whose undo points are no longer in the history. Those changes stay; only the changes it made since are undone.', $session_id);
    }

    /**
     * Whether rollback-session undoes this snapshot on its own, newest
     * first, because it covers only part of its object, or (an A/B
     * experiment, issue #1627) is restored only while its object is as its
     * own write left it (pass 1 of restore_session()).
     */
    private static function is_session_reverse_snapshot(array $snapshot): bool
    {
        return in_array($snapshot['object_type'], [ 'db_rows', 'db_cleanup', 'acf_options', 'option_set', 'redirection_item', 'plugin_table_rows', 'buddypress_rows', 'bbpress_posts', 'crm_rows', 'funnelkit_automations', 'funnelkit_experiment', 'amelia_rows', 'helpdesk_ticket', 'action_scheduler', 'surecart_object', Wc_Shipping_Zone_Snapshot::TYPE, Wc_Shipping_Zone_Snapshot::CREATE_TYPE ], true)
            || self::is_compiled_widget_snapshot($snapshot);
    }

    /**
     * A session's groups with its orders, bookings and memberships newest
     * first, each in a place one of them held (wordpress-mcp#1918): changing
     * one moves the status of those linked to it, so the later one's undo
     * point holds what the earlier change did, and must not be put back last.
     *
     * @template T of array
     * @param array<string, T> $groups
     * @return array<string, T>
     */
    private static function linked_newest_first(array $groups): array
    {
        $linked = [];
        foreach ($groups as $key => $group) {
            if (in_array(self::map_of($group['snapshot'] ?? null)['object_type'] ?? '', Store_Parts::LINKED, true)) {
                $linked[] = $key;
            }
        }
        $places = $linked;
        $out    = [];
        foreach (array_keys($groups) as $key) {
            $take         = in_array($key, $places, true) ? array_pop($linked) ?? $key : $key;
            $out[ $take ] = $groups[ $take ];
        }

        return $out;
    }

    /**
     * Record ledger rows as undone, then restore the snapshot (issue #593).
     * Rows another request undid first are skipped with a warning; a
     * restore that throws releases the claim again and rethrows, so a
     * failed undo stays retryable.
     *
     * @param int[]   $ids   The ledger rows this restore undoes.
     * @param array[] $first Snapshots restored before $snapshot, under the
     *                       same claim (issue #756).
     * @return bool Whether the snapshot was restored.
     */
    private static function claim_and_apply(array $snapshot, array $ids, bool $for_caller, string $label, array $first = []): bool
    {
        if (! Snapshot_Store::claim_rows($ids)) {
            self::warn(sprintf('%s skipped: another request undid it while this rollback ran.', $label));
            return false;
        }
        try {
            foreach ($first as $earlier) {
                self::apply_for_caller($earlier);
            }
            if ($for_caller) {
                self::apply_for_caller($snapshot);
            } else {
                self::apply_snapshot($snapshot);
            }
        } catch (\Throwable $e) {
            Snapshot_Store::release_rollback('', $ids);
            throw $e;
        }
        // A file restore its own site check refused left the file as it
        // was (issue #602), and a creation undo can leave its post untouched
        // (issue #756): not undone, so not recorded or counted as such.
        if (self::restore_failed($snapshot)) {
            Snapshot_Store::release_rollback('', $ids);
            return false;
        }
        Snapshot_Store::finish_rollback('', $ids);
        self::$rows_restored += count($ids);
        return true;
    }

    /** How many of these ledger rows hold a snapshot a personal data erasure redacted. Undecodable rows are left to the unwind, which reports them. */
    private static function erased_rows(array $rows): int
    {
        $erased = 0;
        foreach ($rows as $row) {
            try {
                $erased += Snapshot_Redactor::is_erased(Snapshot::unserialize((string) $row['before_blob'])) ? 1 : 0;
            } catch (\RuntimeException $e) {
                unset($e);
            }
        }
        return $erased;
    }

    /**
     * Refuse a named session the current user did not start, unless they
     * may manage the site. Code running with no user (cron, WP-CLI without
     * --user, a tool undoing its own run) is not acting for anyone and is
     * not refused, like refused_post(). A session with no undo points left
     * is left to restore_session()'s own pruned or unknown answer.
     *
     * @throws Post_Write_Refused When the session belongs to someone else.
     */
    private static function assert_session_owner(string $session_id): void
    {
        $owner = Snapshot_Store::foreign_session_owner($session_id);
        if (null === $owner) {
            return;
        }
        $refusal = new \WP_Error(
            self::REFUSED_NOT_OWNER,
            sprintf(
                0 === $owner
                    ? 'Session "%s" has no recorded owner (it was written outside any user account), so only a site administrator can roll it back. Nothing was restored.'
                    : 'Session "%s" was started by another user, so only they or a site administrator can roll it back. Nothing was restored.',
                $session_id
            ),
            [ 'status' => 403, 'session_id' => $session_id ]
        );
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
        throw new Post_Write_Refused($refusal);
    }

    /**
     * Refuse the whole session when the current user may not undo every
     * operation left in it, before anything is
     * restored. Restoring only the allowed part would leave the session
     * half undone, and the catch-all 'default' session holds every user's
     * writes made without a session_id, so a filtered undo of it would
     * reach far past the caller's own run. Refused rows of other users are
     * counted, not named: list-operations does not show their ids below
     * manage_options either. A row that does not decode is left to the
     * unwind, which reports and skips it.
     *
     * @param array<array-key, mixed> $live The session's ledger rows not yet undone.
     * @throws Post_Write_Refused When any of them may not be undone by the caller.
     */
    private static function assert_session_authorized(string $session_id, array $live): void
    {
        $not_owned = 0;
        $refused   = [];
        foreach ($live as $entry) {
            $row = self::map_of($entry);
            try {
                $snapshot = Snapshot::unserialize(self::str_of($row['before_blob'] ?? ''));
            } catch (\RuntimeException $e) {
                unset($e);
                continue;
            }
            $why = self::operation_refusal($row, $snapshot);
            if (null === $why) {
                continue;
            }
            if (self::REFUSED_NOT_OWNER === $why[0]) {
                ++$not_owned;
                continue;
            }
            $refused[] = [ 'operation_id' => self::str_of($row['operation_id'] ?? ''), 'tool_name' => self::str_of($row['tool_name'] ?? ''), 'reason' => $why[1] ];
        }
        if (0 === $not_owned && [] === $refused) {
            return;
        }

        $parts = [];
        if ($not_owned > 0) {
            $parts[] = sprintf(
                1 === $not_owned ? '%d of its operations was made by another user, and only a site administrator can undo another user\'s operations%s' : '%d of its operations were made by other users, and only a site administrator can undo another user\'s operations%s',
                $not_owned,
                is_multisite() ? ' (only a network administrator, for a network administrator\'s)' : ''
            );
        }
        foreach (array_slice($refused, 0, 3) as $one) {
            $parts[] = sprintf('operation %s (%s): %s', $one['operation_id'], $one['tool_name'], rtrim($one['reason'], '.'));
        }
        if (count($refused) > 3) {
            $parts[] = sprintf('%d more that need capabilities you do not hold', count($refused) - 3);
        }
        $message = sprintf('Session "%s" cannot be rolled back by you: %s. Nothing was restored.', $session_id, implode('; ', $parts));
        if (Snapshot_Store::is_loose_session($session_id)) {
            $message .= ' This is the catch-all session that every write made without a session_id goes to; undo your own changes one at a time with rollback-operation.';
        }

        $refusal = new \WP_Error(
            $not_owned > 0 ? self::REFUSED_NOT_OWNER : self::REFUSED_CAPABILITY,
            $message,
            [ 'status' => 403, 'session_id' => $session_id, 'not_owned' => $not_owned, 'refused' => array_slice($refused, 0, 50) ]
        );
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
        throw new Post_Write_Refused($refusal);
    }

    /**
     * A stable per-object dedup key for restore_session(), derived from the
     * unserialized snapshot rather than the DB row's object_id column. That
     * column is a BIGINT and is always 0 for 'option' snapshots (see
     * Snapshot_Store::db_object_id()); the option's real identity, its name,
     * only exists inside the serialized blob. Keying on the raw column would
     * collapse every distinct option in a session onto the same "option:0"
     * identity, restoring only the first one seen and silently skipping the
     * rest while still counting them as processed.
     */
    private static function object_identity(array $snapshot): string
    {
        // Every compile snapshot is an 'option' snapshot of the ONE shared
        // manifest option, but it only ever describes one widget. Keyed by the
        // option name, all compiles in a session collapsed onto one identity.
        if (self::is_compiled_widget_snapshot($snapshot)) {
            return 'compiled_widget:' . (int) ($snapshot['data']['compiled_widget']['spec_id'] ?? 0);
        }
        if ('option' === $snapshot['object_type']) {
            return 'option:' . $snapshot['data']['name'];
        }
        // A page_build snapshot IS the oldest possible state of its page -
        // "did not exist yet". Keying it as post:<id> lets restore_session's
        // oldest-first dedup pick it over any later 'post' snapshot of the
        // same page, so a session rollback deletes the created page instead
        // of restoring an intermediate edit of it.
        if ('page_build' === $snapshot['object_type']) {
            return 'post:' . $snapshot['object_id'];
        }
        // Same reasoning for a media import: the snapshot IS the oldest state
        // of that attachment ("did not exist yet"), keyed as post:<id> so a
        // session rollback deletes the import instead of restoring any later
        // 'post' snapshot of the same attachment (e.g. an update-media edit).
        if ('media_import' === $snapshot['object_type']) {
            return 'post:' . $snapshot['object_id'];
        }
        // And for a post create-post, duplicate-post or a spec builder
        // created (issue #192): its oldest state is "did not exist yet".
        if (Post_Creation_Snapshot::OBJECT_TYPE === $snapshot['object_type']) {
            return 'post:' . $snapshot['object_id'];
        }
        // And for a comment create-comment or reply-to-comment posted
        // (issue #284): keyed as comment:<id> so a later moderate-comment or
        // edit-comment in the same session cannot bring it back from the trash.
        if (Comment_Creation_Snapshot::OBJECT_TYPE === $snapshot['object_type']) {
            return 'comment:' . $snapshot['object_id'];
        }
        // And for a menu create-menu made, or a user create-user made (issue
        // #598): keyed like the menu's term and the user's own snapshots, so
        // a session that created and then edited one unwinds to "did not
        // exist yet", whose refusal then keeps it if the edit stayed.
        if (Menu_Creation_Snapshot::OBJECT_TYPE === $snapshot['object_type']) {
            return 'nav_menu:' . $snapshot['object_id'];
        }
        if (User_Creation_Snapshot::OBJECT_TYPE === $snapshot['object_type']) {
            return 'user:' . $snapshot['object_id'];
        }
        // And for an order orders.create made (issue #292): keyed like the
        // order's full snapshots, so a session that created and then edited
        // an order unwinds to "did not exist yet" and trashes it.
        if (Wc_Order_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return Wc_Order_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        // Likewise for a zone or webhook a woo-write op created: a session
        // that created and then edited one unwinds to "did not exist yet".
        if (Wc_Shipping_Zone_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return Wc_Shipping_Zone_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        if (Wc_Webhook_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return Wc_Webhook_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        // And for a booking bookings.create made (issue #659).
        if (Wc_Booking_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return Wc_Booking_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        // And for a membership memberships.grant made (PR #573).
        if (Wc_User_Membership_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return Wc_User_Membership_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        // And for a FunnelKit funnel a theme-write op created (issue #500).
        if (FunnelKit_Funnel_Snapshot::CREATE_TYPE === $snapshot['object_type']) {
            return FunnelKit_Funnel_Snapshot::TYPE . ':' . $snapshot['object_id'];
        }
        // And for a product or variation an import created: its oldest
        // state is "did not exist yet", whatever later edits followed.
        if ('wc_product_create' === $snapshot['object_type']) {
            return 'post:' . $snapshot['object_id'];
        }
        // A file write's object_id is its operation id; the object is the
        // file, so a session that wrote one file several times unwinds to the
        // oldest snapshot of it: the file as it was before the session.
        if (File_Write_Snapshot::TYPE === $snapshot['object_type']) {
            return 'file:' . ($snapshot['data']['path'] ?? $snapshot['object_id']);
        }
        // Users, like posts, are identified by an int object_id, so the raw
        // object_type:object_id key is already stable and distinct.
        return $snapshot['object_type'] . ':' . $snapshot['object_id'];
    }

    /** A compile-custom-widget snapshot: one widget's manifest entry plus bytes. */
    private static function is_compiled_widget_snapshot(array $snapshot): bool
    {
        return 'option' === $snapshot['object_type']
            && is_array($snapshot['data']['compiled_widget'] ?? null);
    }

    /**
     * Put the network's active_sitewide_plugins back as a network plugin
     * write found it (issue #557, Plugin_Network_Scope::snapshot_data()).
     */
    private static function restore_network_plugins(array $state): void
    {
        if (! is_multisite()) {
            return;
        }
        if (! empty($state['existed'])) {
            update_site_option('active_sitewide_plugins', (array) ($state['value'] ?? []));
        } else {
            delete_site_option('active_sitewide_plugins');
        }
    }

    private static function restore_compiled_widget_entry(array $state): void
    {
        $manifest = self::compiled_widget_manifest();
        if (null !== $manifest) {
            $manifest::restore_entry($state);
        }
    }

    /**
     * The compiled-widget manifest class, when this build ships it. The only
     * place Rollback_Service names it, so a build without the compiler has
     * exactly one thing to remove.
     */
    private static function compiled_widget_manifest(): ?string
    {
        $class = '\\WPMCP\\Tools\\WidgetBuilder\\Compiler\\Compiled_Widget_Manifest';
        return class_exists($class) ? $class : null;
    }

    /**
     * Restore a WordPress option to its pre-mutation state. Unlike a post,
     * an option has no trash/soft-delete; the only two prior states a
     * mutation could have started from are "existed with this value" (put
     * it back with update_option()) or "didn't exist yet" (the mutation
     * introduced it, so delete_option() removes it entirely rather than
     * leaving a value behind that was never there before).
     */
    private static function apply_option_snapshot(array $snapshot): void
    {
        // A compiled-widget snapshot carries the single manifest entry it
        // changed plus the generated file's previous bytes. Restoring those
        // together is the only correct undo: putting the whole option back
        // would revert every other widget compiled since, and putting the old
        // hash back against the new bytes would leave the widget inert.
        $manifest = self::compiled_widget_manifest();
        if (null !== $manifest && self::is_compiled_widget_snapshot($snapshot)) {
            $manifest::restore($snapshot['data']['compiled_widget']);
            return;
        }

        /*
         * Filter: the option snapshot a rollback is about to put back. An
         * option holding many independent entries (TablePress's table id
         * map, issue #555) narrows it to the entries the undone write
         * touched, so entries written since are kept.
         */
        $snapshot = (array) apply_filters('wpmcp_rollback_option_snapshot', $snapshot);
        $name     = (string) $snapshot['data']['name'];
        if ($snapshot['data']['existed']) {
            update_option($name, $snapshot['data']['value']);
        } else {
            delete_option($name);
        }
        self::options_restored([ $name ]);
    }

    /**
     * Announce the options a rollback just put back (issue #316), so code
     * that derives state from them (a theme's generated CSS) can rebuild it
     * instead of serving what the undone write produced.
     *
     * @param string[] $names
     */
    private static function options_restored(array $names): void
    {
        // A page builder's global design data (issue #391) feeds generated
        // stylesheets its own saves rebuild; rebuild them the way the write did.
        Builder_Design_Refresh::after_options($names);

        /** Action: options restored by a rollback, as a list of option names. */
        do_action('wpmcp_rollback_options_restored', $names);
    }

    /**
     * Put back ONE term's row inside Yoast's `wpseo_taxonomy_meta` option
     * (see Snapshot::capture_yoast_term_seo()), leaving every other term's
     * row as it is now. Goes through write_yoast_term_seo_row(), the same
     * path the write took, which handles Yoast's re-validation of the option
     * and refreshes the term's indexable.
     */
    private static function apply_yoast_term_seo_snapshot(array $snapshot): void
    {
        $data     = (array) $snapshot['data'];
        $taxonomy = (string) ($data['taxonomy'] ?? '');
        $term_id  = (int) ($data['term_id'] ?? 0);
        if ('' === $taxonomy || $term_id <= 0) {
            return;
        }

        $row = ! empty($data['existed']) && is_array($data['row'] ?? null) ? (array) $data['row'] : null;

        self::write_yoast_term_seo_row($taxonomy, $term_id, $row);
    }

    /**
     * Replace every All in One SEO row of one post or term with $rows
     * (issue #294): the SEO write and the rollback of an 'aioseo_row'
     * snapshot both go through here, so the write and its undo take one path.
     * Lives in the safety layer so the restore needs none of the SEO classes.
     *
     * Delete, then insert each row as given, primary key included, so a
     * restore brings back the same ids and an empty $rows leaves none. Any
     * failure is a Mutation_Failed. AIOSEO memoizes SELECTs per request, so
     * its cache for the table is busted when the plugin is loaded.
     *
     * @param array<int, array<string, mixed>> $rows
     * @api pro
     */
    public static function write_aioseo_rows(string $kind, int $id, array $rows): void
    {
        global $wpdb;

        $table = Snapshot::aioseo_table($kind);
        if (null === $table || $id <= 0) {
            return;
        }
        [$name, $column] = $table;

        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- third-party table with no WP API; AIOSEO's own cache is busted below.
            if (false === $wpdb->delete($name, [$column => $id], ['%d'])) {
                throw new Mutation_Failed('Could not clear the SEO row of ' . esc_html($kind) . ' ' . (int) $id . '.');
            }
            foreach ($rows as $row) {
                $row          = (array) $row;
                $row[$column] = $id;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- third-party table with no WP API.
                if (false === $wpdb->insert($name, $row)) {
                    throw new Mutation_Failed('Could not write the SEO row of ' . esc_html($kind) . ' ' . (int) $id . ': ' . esc_html($wpdb->last_error));
                }
            }
        } finally {
            if (function_exists('aioseo')) {
                $db = aioseo()->core->db ?? null;
                if (is_object($db) && method_exists($db, 'bustCache')) {
                    $db->bustCache(Snapshot::AIOSEO_TABLES[$kind][0]);
                }
            }
        }
    }

    /**
     * Replace one term's row inside Yoast's `wpseo_taxonomy_meta` option,
     * or remove it when $row is null. Used by the term SEO write (issue #67)
     * and by the rollback of a 'yoast_term_seo' snapshot, so the write and
     * its undo take one path. Lives here, in the safety layer, so the
     * restore has no dependency on the paid SEO classes.
     *
     * With Yoast loaded every save of the option is re-validated through its
     * sanitize_option filter, and that validation keeps the previously
     * stored value for any key missing from the new row. Yoast also drops a
     * key whose value is its default ('default' for noindex), so a cleared
     * flag would be missing and the old 'noindex' would silently survive.
     * The row is therefore removed in one save (leaving no old value to
     * keep) and written in a second. Both run inside the caller's single
     * Safe_Mutation, after its snapshot.
     *
     * Yoast renders from its indexables table and rebuilds a term's
     * indexable only on `edited_term`, so that core action is fired after
     * the save, or the page would keep showing the old values.
     * @api pro
     */
    public static function write_yoast_term_seo_row(string $taxonomy, int $term_id, ?array $row): void
    {
        $yoast_loaded = class_exists('WPSEO_Taxonomy_Meta');

        $option = get_option(\WPMCP\Safety\Snapshot::YOAST_TAXONOMY_META_OPTION, []);
        $option = is_array($option) ? $option : [];

        if ($yoast_loaded || null === $row) {
            unset($option[$taxonomy][$term_id]);
            if (isset($option[$taxonomy]) && [] === $option[$taxonomy]) {
                unset($option[$taxonomy]);
            }
            update_option(\WPMCP\Safety\Snapshot::YOAST_TAXONOMY_META_OPTION, $option);
        }

        if (null !== $row) {
            $option = get_option(\WPMCP\Safety\Snapshot::YOAST_TAXONOMY_META_OPTION, []);
            $option = is_array($option) ? $option : [];
            if (! isset($option[$taxonomy]) || ! is_array($option[$taxonomy])) {
                $option[$taxonomy] = [];
            }
            $option[$taxonomy][$term_id] = $row;
            update_option(\WPMCP\Safety\Snapshot::YOAST_TAXONOMY_META_OPTION, $option);
        }

        $term = get_term($term_id, $taxonomy);
        if ($yoast_loaded && $term instanceof \WP_Term) {
            clean_term_cache($term_id, $taxonomy);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired so Yoast rebuilds the term indexable.
            do_action('edited_term', $term_id, (int) $term->term_taxonomy_id, $taxonomy, []);
        }
    }

    /**
     * Restore a WooCommerce order's prior status.
     *
     * update-order-status only ever changes the status, so the undo is simply
     * to set the captured status back through WC_Order's CRUD setter, which
     * writes to whichever store (HPOS or legacy CPT) is active. There is no
     * delete-order tool, so the order always still exists here and is restored
     * in place; a null captured status means the order did not exist at
     * capture time, so there is nothing to restore.
     */
    private static function apply_wc_order_snapshot(array $snapshot): void
    {
        if (empty($snapshot['data']['status'])) {
            return;
        }

        if (! function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order((int) $snapshot['object_id']);
        if (! $order) {
            return;
        }

        $order->set_status((string) $snapshot['data']['status']);
        $order->save();
    }

    /**
     * Restore a user's editable profile to its pre-mutation state.
     *
     * Update_User only ever changes profile fields (never role, never
     * password), and there is no delete-user tool, so the user always still
     * exists here and is restored in place: the captured columns go back via
     * wp_update_user() and the usermeta is reconciled the same way the post
     * path reconciles post_meta (purge keys the mutation added, then re-write
     * every captured key/value exactly). user_pass is never in the snapshot,
     * so it is never touched.
     */
    private static function apply_user_snapshot(array $snapshot): void
    {
        $user_id = (int) $snapshot['object_id'];
        if (false === get_userdata($user_id)) {
            self::warn(sprintf('user %d no longer exists, so nothing was restored.', $user_id));
            return;
        }

        if (! empty($snapshot['data']['fields'])) {
            // wp_update_user() unslashes; the snapshot holds raw stored values.
            // Its save filters would rewrite them again, so they stand down.
            $fields = wp_slash(array_merge(['ID' => $user_id], $snapshot['data']['fields']));
            Save_Filters::without(self::USER_SAVE_FILTERS, static fn () => wp_update_user($fields));
            clean_user_cache($user_id);
        }

        $snapshotted_meta = (array) $snapshot['data']['meta'];
        $current_meta     = self::map_of(get_user_meta($user_id));

        // Login sessions and application passwords keep their current
        // values unless the site opts in, so ones revoked since the snapshot
        // stay revoked, snapshots taken before this rule included.
        $kept = self::kept_credential_keys($snapshotted_meta, $current_meta);
        foreach ($kept as $key) {
            unset($snapshotted_meta[ $key ], $current_meta[ $key ]);
        }

        // The meta keys the write itself owns (wpmcp-pro#465), when its
        // snapshot names them; a snapshot without the list is an older one
        // or a pack's, and keeps the full reconcile below.
        $data    = (array) $snapshot['data'];
        $written = isset($data['written_meta']) && is_array($data['written_meta'])
            ? array_map(static fn ($key): string => is_scalar($key) ? (string) $key : '', $data['written_meta'])
            : null;

        // Role keys ({prefix}capabilities, {prefix}user_level, every site's
        // on a network) keep their current values unless the write itself
        // set them (wpmcp-pro#462), so an undo never brings back a role
        // removed since.
        $roles_kept = [];
        foreach (array_keys($snapshotted_meta + $current_meta) as $key) {
            $key = (string) $key;
            if (! self::is_role_meta_key($key) || (null !== $written && in_array($key, $written, true))) {
                continue;
            }
            if (($snapshotted_meta[ $key ] ?? null) !== ($current_meta[ $key ] ?? null)) {
                $roles_kept[] = $key;
            }
            unset($snapshotted_meta[ $key ], $current_meta[ $key ]);
        }

        // Purge a usermeta key that didn't exist at snapshot time: only one
        // the write owns when the snapshot names them, so a key another
        // plugin added since survives the undo.
        foreach (array_keys(array_diff_key($current_meta, $snapshotted_meta)) as $key) {
            if (null === $written || in_array((string) $key, $written, true)) {
                delete_user_meta($user_id, (string) $key);
            }
        }

        // Restore snapshotted keys/values exactly as captured.
        foreach ($snapshotted_meta as $key => $values) {
            delete_user_meta($user_id, $key);
            foreach ((array) $values as $v) {
                add_user_meta($user_id, $key, self::slash_meta_value(maybe_unserialize($v)));
            }
        }

        if ([] !== $kept) {
            self::warn(sprintf(
                'user %d: %s kept their current values, so login sessions and application passwords are not brought back by an undo. An administrator can change this with the %s opt-in.',
                $user_id,
                implode(' and ', $kept),
                self::USER_CREDENTIAL_OPT_IN
            ));
        }
        if ([] !== $roles_kept) {
            self::warn(sprintf(
                'user %d: %s kept their current values, so an undo never brings back a role changed since the snapshot.',
                $user_id,
                implode(' and ', $roles_kept)
            ));
        }
    }

    /** Whether a usermeta key holds a site's roles or user level ({prefix}capabilities, {prefix}N_user_level). */
    private static function is_role_meta_key(string $key): bool
    {
        $db     = $GLOBALS['wpdb'] ?? null;
        $prefix = $db instanceof \wpdb ? $db->base_prefix : 'wp_';

        return 1 === preg_match('/^' . preg_quote($prefix, '/') . '(\d+_)?(capabilities|user_level)$/', $key);
    }

    /** Usermeta keys a user restore leaves as they are, unless the site opts in. */
    private const USER_CREDENTIAL_KEYS = [ 'session_tokens', '_application_passwords' ];

    /**
     * The opt-in (an Opt_In_Settings group, network-wide on multisite) that
     * lets a user restore bring login sessions and application passwords
     * back as well.
     * @api pro
     */
    public const USER_CREDENTIAL_OPT_IN = 'wpmcp_enable_user_credential_restore';

    /**
     * The credential keys this restore leaves at their current values: each
     * one the snapshot or the user holds now, or none while the site opts in.
     *
     * @param array<array-key, mixed> $captured usermeta as captured
     * @param array<array-key, mixed> $current  usermeta as it is now
     * @return list<string>
     */
    private static function kept_credential_keys(array $captured, array $current): array
    {
        // The literal is USER_CREDENTIAL_OPT_IN, spelled out for the hook name sniffs.
        if (in_array(apply_filters('wpmcp_enable_user_credential_restore', false), [ true, 1, '1' ], true)) {
            return [];
        }
        return array_values(array_filter(
            self::USER_CREDENTIAL_KEYS,
            static fn (string $key): bool => array_key_exists($key, $captured) || array_key_exists($key, $current)
        ));
    }

    /** The filters wp_update_comment() runs over a row before it is saved. */
    private const COMMENT_SAVE_FILTERS = [
        'pre_user_id',
        'pre_comment_user_agent',
        'pre_comment_author_name',
        'pre_comment_content',
        'pre_comment_user_ip',
        'pre_comment_author_url',
        'pre_comment_author_email',
        'comment_save_pre',
    ];

    /** The comment columns a save filter can rewrite, pinned to their captured values on restore. */
    private const COMMENT_TEXT_COLUMNS = [
        'comment_content',
        'comment_author',
        'comment_author_email',
        'comment_author_url',
        'comment_author_IP',
        'comment_agent',
    ];

    /** The filters wp_update_user() runs over the profile fields a snapshot holds. */
    private const USER_SAVE_FILTERS = [
        'pre_user_display_name',
        'pre_user_email',
        'pre_user_url',
        'pre_user_nickname',
        'pre_user_first_name',
        'pre_user_last_name',
        'pre_user_description',
    ];

    /**
     * The filters wp_insert_post() runs over the text columns a post
     * snapshot holds (sanitize_post() in the db context): the content,
     * excerpt and title, plus the content_filtered column that shares the
     * content's kses. For a user without unfiltered_html these carry kses.
     */
    private const POST_SAVE_FILTERS = Save_Filters::POST;

    /**
     * The sanitize filters add_post_meta() runs over each of these keys.
     * Core kses-filters the footnotes key this way for a user without
     * unfiltered_html, and a registered meta's sanitize callback hooks here too.
     *
     * @param string[] $keys
     * @return string[]
     */
    private static function post_meta_save_filters(int $post_id, array $keys): array
    {
        $subtype = (string) get_object_subtype('post', $post_id);
        $hooks   = [];
        foreach ($keys as $key) {
            $hooks[] = 'sanitize_post_meta_' . $key;
            if ('' !== $subtype) {
                $hooks[] = 'sanitize_post_meta_' . $key . '_for_' . $subtype;
            }
        }
        return $hooks;
    }

    /**
     * Give the revisions a post restore saved the restored meta (issue #872).
     *
     * wp_update_post() saves a revision before the snapshotted meta is back,
     * and a builder that copies its layout rows onto each revision on
     * save_post (Cornerstone's _cornerstone_data, Elementor's _elementor_data,
     * core's revisioned meta) copies the layout being undone. Only rows the
     * revision already carries are touched: a snapshotted key gets the
     * restored values, a key the restore purged from the post goes. Only
     * revisions this restore created are written, so earlier history keeps
     * what it recorded.
     *
     * @param int[]                $revision_ids
     * @param array<string, array> $snapshotted_meta
     * @param string[]             $purged_keys
     */
    private static function sync_restore_revisions(int $post_id, array $revision_ids, array $snapshotted_meta, array $purged_keys): void
    {
        foreach (array_unique($revision_ids) as $revision_id) {
            if ($revision_id <= 0 || wp_is_post_revision($revision_id) !== $post_id) {
                continue;
            }
            $keys = array_map('strval', array_keys((array) get_metadata('post', $revision_id)));
            $keys = array_values(array_filter($keys, static fn (string $key): bool => isset($snapshotted_meta[ $key ]) || in_array($key, $purged_keys, true)));
            if ([] === $keys) {
                continue;
            }
            Save_Filters::without(self::post_meta_save_filters($revision_id, $keys), static function () use ($revision_id, $keys, $snapshotted_meta): void {
                foreach ($keys as $key) {
                    // The *_metadata() calls, since the post meta wrappers
                    // write to a revision's parent instead.
                    delete_metadata('post', $revision_id, $key);
                    foreach ((array) ($snapshotted_meta[ $key ] ?? []) as $v) {
                        add_metadata('post', $revision_id, $key, self::slash_meta_value(maybe_unserialize($v)));
                    }
                }
            });
        }
    }

    /**
     * Restore a comment to its pre-mutation state.
     *
     * moderate-comment and edit-comment only ever change an existing comment
     * (status, content, author fields), so in that case the comment still
     * exists here and is restored in place: the captured row goes back via
     * wp_update_comment() and the commentmeta is reconciled the same way the
     * post/user paths reconcile their meta (purge keys the mutation added,
     * then re-write every captured key/value exactly).
     *
     * delete-comment (force) destroys the row entirely, so wp_update_comment()
     * would silently no-op. When the comment no longer exists it is resurrected
     * via wp_insert_comment() instead. WordPress core has NO import_id
     * equivalent for comments, so the original comment_ID CANNOT be preserved:
     * the resurrected comment gets a fresh auto-increment ID. Rather than fail
     * or pretend otherwise, the content, author, status, dates, thread
     * association and commentmeta are restored honestly under the new ID.
     */
    private static function apply_comment_snapshot(array $snapshot): void
    {
        if (! $snapshot['data']['comment']) {
            return;
        }

        $comment_id = (int) $snapshot['object_id'];

        if (get_comment($comment_id)) {
            self::update_comment_verbatim((array) $snapshot['data']['comment']);
            clean_comment_cache($comment_id);
            self::reconcile_comment_meta($comment_id, (array) $snapshot['data']['meta']);
            return;
        }

        $restored_id = self::resurrect_comment($snapshot['data']['comment'], (array) $snapshot['data']['meta']);
        Comment_Replies::relink(
            array_map('intval', (array) ($snapshot['data']['replies'] ?? [])),
            (int) ($snapshot['data']['comment']['comment_parent'] ?? 0),
            $restored_id
        );
    }

    /**
     * Write a captured comment row back through wp_update_comment() without
     * its save filters touching the text columns.
     *
     * wp_update_comment() runs the comment save filters (kses, balanceTags,
     * the note mention class sanitizer) over the row, which would rewrite
     * the captured HTML instead of restoring it. Lifting those filters is
     * not enough on its own: when wp_filter_kses is not hooked, core hooks
     * it again itself for a commenter without unfiltered_html. So the text
     * columns are also pinned to their captured values on
     * wp_update_comment_data, the last stop before the row is written. The
     * update still runs through core, so status transitions, comment counts
     * and the edit_comment action behave as for any other update.
     */
    private static function update_comment_verbatim(array $captured): void
    {
        $pin = static function ($data) use ($captured) {
            if (is_array($data)) {
                foreach (self::COMMENT_TEXT_COLUMNS as $column) {
                    if (array_key_exists($column, $captured)) {
                        $data[ $column ] = $captured[ $column ];
                    }
                }
            }
            return $data;
        };
        $row = wp_slash($captured);

        Save_Filters::without(self::COMMENT_SAVE_FILTERS, static function () use ($row, $pin) {
            add_filter('wp_update_comment_data', $pin, PHP_INT_MAX);
            try {
                return wp_update_comment($row);
            } finally {
                remove_filter('wp_update_comment_data', $pin, PHP_INT_MAX);
            }
        });
    }

    /**
     * Re-insert a force-deleted comment. The original comment_ID cannot be
     * reused (no import_id for comments in WordPress core), so it is dropped
     * and WordPress assigns a new one; every other captured field, plus the
     * commentmeta, is restored under that new ID.
     */
    private static function resurrect_comment(array $comment_row, array $meta): int
    {
        unset($comment_row['comment_ID']);
        $new_comment_id = wp_insert_comment(wp_slash($comment_row));
        if (! $new_comment_id) {
            throw new Mutation_Failed('Rollback failed to resurrect a force-deleted comment.');
        }
        self::reconcile_comment_meta((int) $new_comment_id, $meta);
        return (int) $new_comment_id;
    }

    /**
     * Reconcile a comment's commentmeta back to the captured map: delete any
     * key the mutation added, then re-write every captured key/value exactly.
     * Shared by the in-place restore and the resurrection path.
     */
    private static function reconcile_comment_meta(int $comment_id, array $snapshotted_meta): void
    {
        $current_meta = get_comment_meta($comment_id);

        foreach (array_keys(array_diff_key($current_meta, $snapshotted_meta)) as $key) {
            delete_comment_meta($comment_id, $key);
        }

        foreach ($snapshotted_meta as $key => $values) {
            delete_comment_meta($comment_id, $key);
            foreach ((array) $values as $v) {
                add_comment_meta($comment_id, $key, self::slash_meta_value(maybe_unserialize($v)));
            }
        }
    }

    /**
     * Columns from a full get_post($id, ARRAY_A) row that are safe to feed
     * back into wp_update_post()/wp_insert_post(). Excluded:
     *  - 'ID' is merged in separately by the caller.
     *  - 'filter' is a WP_Post runtime property (value 'raw'), not a real
     *    column; wp_insert_post() would choke trying to sanitize it as post
     *    data via sanitize_post() semantics for an unknown filter context.
     *  - 'comment_count' is derived (recalculated from the comments table),
     *    never written directly.
     *  - 'guid' is dropped for the in-place wp_update_post() path per the
     *    fix brief: wp_update_post() ignores it anyway (it always re-reads
     *    the existing row's guid for updates), so passing it is a no-op
     *    there but excluding it avoids relying on that internal behavior.
     *    The resurrection path (wp_insert_post with import_id) keeps guid,
     *    since there the original value both matters (permalink identity)
     *    and is honored by WordPress core.
     */
    private static function restore_columns(array $post, bool $keep_guid): array
    {
        $excluded = ['ID', 'filter', 'comment_count'];
        if (! $keep_guid) {
            $excluded[] = 'guid';
        }
        return array_diff_key($post, array_flip($excluded));
    }

    /**
     * Columns core rewrites on every save, so they are put back directly
     * after the wp_update_post()/wp_insert_post() restore.
     *
     * - guid: both core write paths run it through its db-context sanitizing
     *   filters, which entity-encode the "&" in a custom post type's
     *   "?post_type=x&p=N" guid ("&#038;" on an update, "&amp;" on an
     *   insert), so a post a write merely re-saved came back with a
     *   different guid than it had.
     * - post_modified, post_modified_gmt: wp_update_post() always stamps the
     *   current time and wp_insert_post() copies post_date, so every
     *   rollback reset them (issue #320).
     * - post_date: a draft's date floats (post_date_gmt stays zero) and
     *   wp_update_post() moves it to the current time on every save unless
     *   edit_date is set, so a restored draft came back dated now (#498).
     *
     * A restore that promises the captured row should return the captured
     * row.
     */
    private const VERBATIM_POST_COLUMNS = ['guid', 'post_date', 'post_modified', 'post_modified_gmt'];

    /**
     * Write the captured values of VERBATIM_POST_COLUMNS back byte for byte.
     * A column the snapshot lacks (older blobs) or holds empty is left as
     * core wrote it, so this is a no-op for snapshots that never had them.
     */
    private static function restore_verbatim_columns(int $object_id, array $captured): void
    {
        $current = get_post($object_id, ARRAY_A);
        if (! $current) {
            return;
        }
        $changes = [];
        foreach (self::VERBATIM_POST_COLUMNS as $column) {
            $value = $captured[ $column ] ?? null;
            if (is_string($value) && '' !== $value && ($current[ $column ] ?? null) !== $value) {
                $changes[ $column ] = $value;
            }
        }
        if ([] === $changes) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core offers no unsanitized write of these columns; the post cache is cleaned below.
        $wpdb->update($wpdb->posts, $changes, [ 'ID' => $object_id ], array_fill(0, count($changes), '%s'), [ '%d' ]);
        clean_post_cache($object_id);
    }

    /**
     * True if $current (a live get_post(ARRAY_A) row) is plausibly the same
     * post the snapshot was captured from, rather than a different post that
     * has since reclaimed the same ID. post_date_gmt is set once at
     * creation and never changes on update, making it a reliable identity
     * check that costs nothing extra to capture.
     *
     * Except for a draft with a floating date (post_date_gmt still the zero
     * date): its first save to any other status, trash included, stamps
     * both dates with the time of that save (issue #589). The snapshot of
     * such a draft has no fixed date to compare, so the post type stands in
     * for it; an id is only ever reclaimed by an explicit import_id after
     * the original row was deleted.
     */
    private static function is_same_post(array $current, array $snapshotted): bool
    {
        $captured = $snapshotted['post_date_gmt'] ?? null;
        if ('0000-00-00 00:00:00' === $captured) {
            return ($current['post_type'] ?? null) === ($snapshotted['post_type'] ?? null);
        }
        return ($current['post_date_gmt'] ?? null) === $captured;
    }

    /**
     * Take a post the snapshot predates out of the trash the WordPress way
     * before its columns are written back (issue #589): wp_untrash_post()
     * fires untrash_post and untrashed_post, deletes _wp_trash_meta_status
     * and _wp_trash_meta_time, gives the slug back from _wp_desired_post_slug
     * and returns the comments wp_trash_post() moved to post-trashed. The
     * status it restores is the snapshot's own, not core's default draft.
     * A post that is not in the trash, or a snapshot taken while it already
     * was, needs nothing here.
     *
     * @param array<string, mixed> $current     The post row as it is now.
     * @param array<string, mixed> $snapshotted The post row the snapshot holds.
     */
    private static function untrash_for_restore(int $post_id, array $current, array $snapshotted): void
    {
        $status = (string) ($snapshotted['post_status'] ?? '');
        if ('trash' !== ($current['post_status'] ?? '') || '' === $status || 'trash' === $status) {
            return;
        }
        $to_status = static fn (): string => $status;
        add_filter('wp_untrash_post_status', $to_status, PHP_INT_MAX);
        try {
            Save_Filters::untrash_post($post_id);
        } finally {
            remove_filter('wp_untrash_post_status', $to_status, PHP_INT_MAX);
        }
    }

    /**
     * Every object_type apply_snapshot() below actually knows how to restore.
     * List_Operations reads this rather than keeping its own copy: the copy
     * had gone stale for six object types at once, so every one of those
     * operations was reported to agents (and to the audit-log screen's
     * Restore button) as un-rollbackable while the tools that wrote them
     * reported recoverable: true. Add a branch below, get the listing for
     * free.
     *
     * @return string[]
     * @api pro
     */
    public static function restorable_object_types(): array
    {
        $core = [
            'post',
            'option',
            'user',
            'comment',
            'wc_order',
            'wc_order_full',
            'wc_order_create',
            'wc_subscription',
            'wc_booking',
            'wc_booking_create',
            'wc_booking_rules',
            'wc_user_membership',
            'wc_user_membership_create',
            'wc_shipping_zone',
            'wc_shipping_zone_create',
            'wc_webhook',
            'wc_webhook_create',
            'db_rows',
            'redirect',
            'term',
            'yoast_term_seo',
            'aioseo_row',
            'redirection_item',
            'plugin_table_rows',
            'buddypress_rows',
            'bbpress_posts',
            'crm_rows',
            'funnelkit_automations',
            'helpdesk_ticket',
            'action_scheduler',
            'gamipress_user',
            'surecart_object',
            'funnelkit_funnel',
            'funnelkit_funnel_create',
            'funnelkit_experiment',
            'amelia_rows',
            'db_cleanup',
            'wc_tax_rate',
            'wc_tax_rate_create',
            'php_snippet',
            'code_snippet',
            'page_build',
            'media_import',
            'wc_product_create',
            Post_Creation_Snapshot::OBJECT_TYPE,
            Comment_Creation_Snapshot::OBJECT_TYPE,
            Menu_Creation_Snapshot::OBJECT_TYPE,
            User_Creation_Snapshot::OBJECT_TYPE,
            'elementor_global_classes',
            'elementor_global_variables',
            'theme_scaffold',
            'package_install',
            'acf_structure',
            'acf_options',
            'option_set',
            'site_template',
            'core_files',
            'file_write',
        ];
        // And the types active modules declare with #[Snapshot_Type] (wpmcp-pro#377).
        return array_values(array_unique(array_merge($core, Module_Snapshots::types())));
    }

    /**
     * Restore an object to the exact state captured in $snapshot.
     *
     * For 'post' objects this must be a FULL restore, not an additive merge:
     * any meta key that exists on the object now but was NOT present in the
     * snapshot (i.e. it was added by the mutation being undone) must be
     * deleted. Otherwise a rollback can leave orphan meta behind, violating
     * the safety invariant that a restored object matches its pre-mutation
     * state exactly.
     *
     * A force-deleted post's row is gone entirely (unlike trash, which only
     * changes post_status), so wp_update_post() would silently no-op here.
     * When the post no longer exists, re-insert it at the same ID via
     * wp_insert_post()'s import_id instead of updating it.
     *
     * Both paths now pass the FULL captured row (post_type, post_author,
     * post_parent, post_name/slug, dates, menu_order, post_excerpt,
     * comment_status, ping_status, etc.), not just content/title/status:
     * a partial restore silently reconstructs missing columns from
     * wp_insert_post()'s defaults, e.g. a force-deleted 'page' comes back
     * as a plain 'post'.
     *
     * wp_insert_post()'s import_id is only honored if that ID is free; on a
     * collision it silently falls back to a new auto-increment ID. If that
     * happens here we'd otherwise end up with a "restored" post masquerading
     * at the wrong ID with no error, so the returned ID is verified against
     * the requested one and a Mutation_Failed is thrown on any mismatch or
     * WP_Error instead of leaving that wrong-ID post in place.
     *
     * Whether to update in place or resurrect is decided by identity, not
     * mere existence of a row at $object_id: post_date_gmt is immutable
     * after creation, so if a post exists at that ID but its post_date_gmt
     * doesn't match the snapshot, it is a DIFFERENT post that has since
     * reclaimed the original ID (e.g. a manual re-import after the original
     * was force-deleted), not the object being rolled back. Treating that
     * case as "exists, update in place" would silently overwrite an
     * unrelated post's content; routing it through resurrect() instead lets
     * the import_id collision check catch it and fail loudly.
     *
     * A 'files' entry in $snapshot['data'] (only ever present for an
     * attachment's force-delete snapshot, see Delete_Media/File_Backup) is
     * restored LAST, after the post row above is back: the physical bytes
     * are only meaningful once the attachment record they belong to exists
     * again. Every other object type, and posts without a 'files' key,
     * never reach that branch, so this is purely additive.
     * @api pro
     */
    public static function apply_snapshot(array $snapshot): void
    {
        // A restore MySQL refused is no restore (wordpress-mcp#1932).
        $mark   = Database_Failures::mark();
        $warned = count(self::$warnings);
        self::apply_snapshot_now($snapshot);
        Database_Failures::assert_restored($mark, $snapshot, count(self::$warnings) > $warned);
    }

    /**
     * Put posts back in the translation groups they were in.
     *
     * @param array<array-key, mixed> $places
     * @throws Mutation_Failed When the multilingual plugin is not active.
     */
    private static function restore_translation_links(array $places): void
    {
        $warnings = apply_filters('wpmcp_rollback_translation_links', [], $places);
        foreach (is_array($warnings) ? array_filter($warnings, 'is_string') : [] as $warning) {
            self::warn($warning);
        }
    }

    /** @param array<array-key, mixed> $snapshot */
    private static function apply_snapshot_now(array $snapshot): void
    {
        // Every restore path ends here, so a snapshot a personal data
        // erasure redacted (issue #478) is refused even by a caller that
        // skipped the checks in restore_operation() and restore_session().
        if (Snapshot_Redactor::is_erased($snapshot)) {
            throw new Mutation_Failed('Rollback refused: ' . esc_html(Snapshot_Redactor::refusal($snapshot)));
        }
        // A write that held the multilingual plugin's sync between
        // translations off (apply-page-text, issue #498) is undone the same
        // way, so restoring the translation never rewrites its source.
        if (! empty($snapshot['data']['hold_translation_sync'])) {
            unset($snapshot['data']['hold_translation_sync']);
            do_action('wpmcp_rollback_hold_translation_sync');
            try {
                self::apply_snapshot($snapshot);
            } finally {
                do_action('wpmcp_rollback_release_translation_sync');
            }
            return;
        }
        // The translation groups go back before the post, whose own terms
        // name the group it was in (wpmcp-pro#1180).
        if (is_array($snapshot['data'] ?? null) && is_array($snapshot['data'][ self::TRANSLATION_LINKS_KEY ] ?? null)) {
            $places = $snapshot['data'][ self::TRANSLATION_LINKS_KEY ];
            unset($snapshot['data'][ self::TRANSLATION_LINKS_KEY ]);
            self::restore_translation_links($places);
            self::apply_snapshot($snapshot);
            return;
        }
        // A post snapshot that also carries a compiled widget's enabled flag
        // (set-widget-status, update-custom-widget): restore the post first,
        // then the flag, so the undo brings back the spec AND the compiled
        // path it was rendering through.
        // A network plugin write (issue #557) put back the site's
        // active_plugins and the network's active_sitewide_plugins.
        if (is_array($snapshot['data']['network_plugins'] ?? null)) {
            $network = $snapshot['data']['network_plugins'];
            unset($snapshot['data']['network_plugins']);
            self::apply_snapshot($snapshot);
            self::restore_network_plugins($network);
            return;
        }
        if (is_array($snapshot['data']['compiled_widget_entry'] ?? null)) {
            $entry = $snapshot['data']['compiled_widget_entry'];
            unset($snapshot['data']['compiled_widget_entry']);
            self::apply_snapshot($snapshot);
            self::restore_compiled_widget_entry($entry);
            return;
        }

        // Terms the write created as a side effect go once the rest of the
        // snapshot is back (issue #588, Term_Restore::remove_created()).
        $created_terms = Term_Restore::take_created($snapshot);
        if ([] !== $created_terms) {
            self::apply_snapshot($snapshot);
            foreach (Term_Restore::remove_created($created_terms) as $warning) {
                self::warn($warning);
            }
            return;
        }

        if ('option' === $snapshot['object_type']) {
            self::apply_option_snapshot($snapshot);
            return;
        }

        if ('user' === $snapshot['object_type']) {
            self::apply_user_snapshot($snapshot);
            return;
        }

        if ('comment' === $snapshot['object_type']) {
            self::apply_comment_snapshot($snapshot);
            return;
        }

        // A restored order, subscription or booking status fires the reverse
        // transition; the undo sends the customer no email (wpmcp-pro#353).
        if ('wc_order' === $snapshot['object_type']) {
            Wc_Mail_Hold::run(static fn () => self::apply_wc_order_snapshot($snapshot));
            return;
        }

        // Wc_Order_Snapshot::TYPE and ::CREATE_TYPE, spelled as literals so
        // the restorable-types parity test sees them.
        if ('wc_order_full' === $snapshot['object_type']) {
            $warning = Wc_Mail_Hold::run(static fn () => Wc_Order_Snapshot::restore($snapshot));
            if (null !== $warning) {
                self::warn($warning);
            }
            return;
        }

        // Wc_Subscription_Snapshot::TYPE (issue #658), a literal for the
        // restorable-types parity test.
        if ('wc_subscription' === $snapshot['object_type']) {
            self::warn_if(Wc_Mail_Hold::run(static fn () => Wc_Subscription_Snapshot::restore($snapshot)));
            return;
        }

        // Wc_Booking_Snapshot::TYPE, ::CREATE_TYPE and ::RULES_TYPE (issue
        // #659), literals for the restorable-types parity test.
        if ('wc_booking' === $snapshot['object_type']) {
            self::warn_if(Wc_Mail_Hold::run(static fn () => Wc_Booking_Snapshot::restore($snapshot)));
            return;
        }
        if ('wc_booking_create' === $snapshot['object_type']) {
            self::warn_if(Wc_Booking_Snapshot::undo_creation($snapshot));
            return;
        }
        if ('wc_booking_rules' === $snapshot['object_type']) {
            self::warn_if(Wc_Booking_Snapshot::restore_rules($snapshot));
            return;
        }

        // Wc_User_Membership_Snapshot::TYPE and ::CREATE_TYPE (PR #573),
        // literals for the restorable-types parity test.
        if ('wc_user_membership' === $snapshot['object_type']) {
            self::warn_if(Wc_User_Membership_Snapshot::restore($snapshot));
            return;
        }
        if ('wc_user_membership_create' === $snapshot['object_type']) {
            self::warn_if(Wc_User_Membership_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('wc_order_create' === $snapshot['object_type']) {
            $warning = Wc_Mail_Hold::run(static fn () => Wc_Order_Snapshot::undo_creation($snapshot));
            if (null !== $warning) {
                self::warn($warning);
            }
            return;
        }

        // Wc_Shipping_Zone_Snapshot and Wc_Webhook_Snapshot types, spelled
        // as literals for the restorable-types parity test (issue #292).
        if ('wc_shipping_zone' === $snapshot['object_type']) {
            self::warn_if(Wc_Shipping_Zone_Snapshot::restore($snapshot));
            return;
        }

        if ('wc_shipping_zone_create' === $snapshot['object_type']) {
            self::warn_if(Wc_Shipping_Zone_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('wc_webhook' === $snapshot['object_type']) {
            self::warn_if(Wc_Webhook_Snapshot::restore($snapshot));
            return;
        }

        if ('wc_webhook_create' === $snapshot['object_type']) {
            self::warn_if(Wc_Webhook_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('db_rows' === $snapshot['object_type']) {
            self::apply_db_rows_snapshot($snapshot);
            return;
        }

        if ('redirect' === $snapshot['object_type']) {
            self::apply_redirect_snapshot($snapshot);
            return;
        }

        if ('term' === $snapshot['object_type']) {
            self::apply_term_snapshot($snapshot);
            return;
        }

        if ('yoast_term_seo' === $snapshot['object_type']) {
            self::apply_yoast_term_seo_snapshot($snapshot);
            return;
        }

        if ('wc_tax_rate' === $snapshot['object_type']) {
            self::apply_wc_tax_rate_snapshot($snapshot);
            return;
        }

        // Wc_Tax_Rate_Creation_Snapshot::OBJECT_TYPE, spelled as a literal
        // for the restorable-types parity test (issue #761).
        if ('wc_tax_rate_create' === $snapshot['object_type']) {
            self::warn_if(Wc_Tax_Rate_Creation_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('aioseo_row' === $snapshot['object_type']) {
            $data = (array) $snapshot['data'];
            if (! empty($data['table_exists'])) {
                self::write_aioseo_rows((string) ($data['kind'] ?? ''), (int) ($data['id'] ?? 0), (array) ($data['rows'] ?? []));
            }
            return;
        }

        if ('redirection_item' === $snapshot['object_type']) {
            self::warn_if(Redirection_Item_Snapshot::restore($snapshot));
            return;
        }

        // Plugin_Table_Rows_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('plugin_table_rows' === $snapshot['object_type']) {
            Plugin_Table_Rows_Snapshot::restore($snapshot);
            /**
             * Action: a plugin table's rows were put back by a rollback
             * (issue #867), so an integration that caches what it derives
             * from them can rebuild it. Passes the rows' kind.
             */
            do_action('wpmcp_rollback_table_rows_restored', (string) ($snapshot['data']['kind'] ?? ''));
            return;
        }

        // Db_Cleanup_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('db_cleanup' === $snapshot['object_type']) {
            self::warn_if(Db_Cleanup_Snapshot::restore($snapshot));
            return;
        }

        // BuddyPress_Rows_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('buddypress_rows' === $snapshot['object_type']) {
            self::warn_if(BuddyPress_Rows_Snapshot::restore($snapshot));
            return;
        }

        // BbPress_Posts_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('bbpress_posts' === $snapshot['object_type']) {
            self::warn_if(BbPress_Posts_Snapshot::restore($snapshot));
            return;
        }

        // Helpdesk_Ticket_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('helpdesk_ticket' === $snapshot['object_type']) {
            self::warn_if(Helpdesk_Ticket_Snapshot::restore($snapshot));
            return;
        }

        // Action_Scheduler_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('action_scheduler' === $snapshot['object_type']) {
            self::warn_if(Action_Scheduler_Snapshot::restore($snapshot));
            return;
        }

        // Gamipress_User_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('gamipress_user' === $snapshot['object_type']) {
            self::warn_if(Gamipress_User_Snapshot::restore($snapshot));
            return;
        }

        // SureCart_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('surecart_object' === $snapshot['object_type']) {
            self::warn_if(SureCart_Snapshot::restore($snapshot));
            return;
        }

        // Crm_Rows_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('crm_rows' === $snapshot['object_type']) {
            self::warn_if(Crm_Rows_Snapshot::restore($snapshot));
            return;
        }

        // FunnelKit_Automations_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('funnelkit_automations' === $snapshot['object_type']) {
            self::warn_if(FunnelKit_Automations_Snapshot::restore($snapshot));
            return;
        }

        // FunnelKit_Funnel_Snapshot::TYPE and ::CREATE_TYPE, spelled as
        // literals for the restorable-types parity test (issue #500).
        if ('funnelkit_funnel' === $snapshot['object_type']) {
            self::warn_if(FunnelKit_Funnel_Snapshot::restore($snapshot));
            return;
        }

        if ('funnelkit_funnel_create' === $snapshot['object_type']) {
            self::warn_if(FunnelKit_Funnel_Snapshot::undo_creation($snapshot));
            return;
        }

        // FunnelKit_Experiment_Snapshot::TYPE, spelled as a literal for the restorable-types parity test (issue #1627).
        if ('funnelkit_experiment' === $snapshot['object_type']) {
            self::warn_if(FunnelKit_Experiment_Snapshot::restore($snapshot));
            return;
        }

        // Amelia_Rows_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('amelia_rows' === $snapshot['object_type']) {
            self::warn_if(Amelia_Rows_Snapshot::restore($snapshot));
            return;
        }

        if ('php_snippet' === $snapshot['object_type']) {
            self::apply_php_snippet_snapshot($snapshot);
            return;
        }

        // Code_Snippet_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('code_snippet' === $snapshot['object_type']) {
            self::warn_if(Code_Snippet_Snapshot::restore($snapshot));
            return;
        }

        if ('page_build' === $snapshot['object_type']) {
            self::apply_page_build_snapshot($snapshot);
            return;
        }

        if ('media_import' === $snapshot['object_type']) {
            self::apply_media_import_snapshot($snapshot);
            return;
        }

        if ('wc_product_create' === $snapshot['object_type']) {
            self::apply_wc_product_create_snapshot($snapshot);
            return;
        }

        // Spelled as a literal (Post_Creation_Snapshot::OBJECT_TYPE) like
        // every other branch here, so the restorable-types parity test sees it.
        if ('post_create' === $snapshot['object_type']) {
            self::apply_post_create_snapshot($snapshot);
            return;
        }

        // Comment_Creation_Snapshot::OBJECT_TYPE, spelled as a literal for the same reason.
        if ('comment_create' === $snapshot['object_type']) {
            self::apply_comment_create_snapshot($snapshot);
            return;
        }

        // Menu_Creation_Snapshot::OBJECT_TYPE and User_Creation_Snapshot::OBJECT_TYPE,
        // spelled as literals for the restorable-types parity test (issue #598).
        if ('menu_create' === $snapshot['object_type']) {
            self::warn_if(Menu_Creation_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('user_create' === $snapshot['object_type']) {
            self::warn_if(User_Creation_Snapshot::undo_creation($snapshot));
            return;
        }

        if ('elementor_global_classes' === $snapshot['object_type']) {
            self::apply_elementor_global_classes_snapshot($snapshot);
            return;
        }

        if ('elementor_global_variables' === $snapshot['object_type']) {
            self::apply_elementor_global_variables_snapshot($snapshot);
            return;
        }

        if ('theme_scaffold' === $snapshot['object_type']) {
            self::apply_theme_scaffold_snapshot($snapshot);
            return;
        }

        // Site_Template_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('site_template' === $snapshot['object_type']) {
            Site_Template_Snapshot::restore($snapshot);
            return;
        }

        if ('package_install' === $snapshot['object_type']) {
            self::apply_package_install_snapshot($snapshot);
            return;
        }

        // File_Write_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('file_write' === $snapshot['object_type']) {
            foreach (File_Write_Snapshot::restore($snapshot) as $warning) {
                self::warn($warning);
            }
            return;
        }

        // Core_Files_Snapshot::TYPE, spelled as a literal for the restorable-types parity test.
        if ('core_files' === $snapshot['object_type']) {
            foreach (Core_Files_Snapshot::restore($snapshot) as $warning) {
                self::warn($warning);
            }
            return;
        }

        if ('acf_structure' === $snapshot['object_type']) {
            self::apply_acf_structure_snapshot($snapshot);
            return;
        }

        if ('acf_options' === $snapshot['object_type']) {
            self::apply_acf_options_snapshot($snapshot);
            return;
        }

        if ('option_set' === $snapshot['object_type']) {
            self::apply_option_set_snapshot($snapshot);
            return;
        }

        // A type a module declares with #[Snapshot_Type] (wpmcp-pro#377): its
        // own restorer puts it back, or the undo is refused.
        if (Module_Snapshots::is_module_type(self::str_of($snapshot['object_type'] ?? ''))) {
            Module_Snapshots::restore($snapshot);
            return;
        }

        if ('post' !== $snapshot['object_type']) {
            return;
        }

        $object_id = (int) $snapshot['object_id'];
        // An earlier version could take an undo point of a revision. Its own
        // rows go back (add_metadata(), not add_post_meta(), which would
        // write the revision's meta over the live post's).
        $revision_of = (int) wp_is_post_revision($object_id);
        if ($revision_of > 0) {
            self::warn(sprintf('Post %1$d is a revision of post %2$d. Only the revision was put back: if the change also reached post %2$d itself, check that post by hand.', $object_id, $revision_of));
        }
        // The parts of the post the undo restores (its restoration
        // footprint, Conflict_State): null restores the whole post, as an
        // undo point without a scope always did.
        $restore_keys = self::restore_keys_of($snapshot);
        $current_row  = get_post($object_id, ARRAY_A);
        // The meta as the undo found it: keys outside the footprint keep
        // these values, whatever the column write below makes save hooks do.
        $meta_before_restore = get_post_meta($object_id);
        $snapshot_data = self::map_of($snapshot['data'] ?? []);
        if (null !== $restore_keys && is_array($snapshot_data['post'] ?? null) && is_array($current_row)) {
            $snapshot_data['post'] = Conflict_State::scoped_columns($snapshot_data['post'], $current_row, $restore_keys);
            $snapshot['data']      = $snapshot_data;
        }

        // Revisions saved while the row goes back (issue #872): a builder
        // copies its layout meta onto each one on save_post, before the
        // snapshotted meta below is back, so they are corrected after it.
        $restore_revisions = [];
        $collect_revision  = static function ($revision_id) use (&$restore_revisions): void {
            $restore_revisions[] = (int) $revision_id;
        };
        add_action('_wp_put_post_revision', $collect_revision);
        // A save_post listener can render the page (an SEO plugin building
        // its link index through the_content) and, when the builder's render
        // throws and the listener swallows it, leave the builder's output
        // buffers open; in a REST request their HTML would then be flushed
        // around the JSON response. Buffers opened during the restore and
        // still open after it hold only that half-rendered HTML, so they are
        // discarded (wpmcp-pro#310).
        $ob_level = ob_get_level();
        try {
            if ($snapshot['data']['post']) {
                $current = get_post($object_id, ARRAY_A);
                if ($current && self::is_same_post($current, $snapshot['data']['post'])) {
                    self::untrash_for_restore($object_id, $current, (array) $snapshot['data']['post']);
                    $postarr = array_merge(['ID' => $object_id], self::restore_columns($snapshot['data']['post'], false));
                    // wp_update_post() unslashes its input; the snapshot holds
                    // the raw stored columns, so they are slashed first or every
                    // backslash (block JSON escapes such as \u003c) is lost.
                    // Its save filters would rewrite the stored HTML (kses for
                    // a user without unfiltered_html), so they stand down.
                    $postarr = wp_slash($postarr);
                    Save_Filters::without(self::POST_SAVE_FILTERS, static fn () => wp_update_post($postarr));
                } else {
                    self::resurrect($object_id, $snapshot['data']['post'], $snapshot['data']['comments'] ?? []);
                }
                self::restore_verbatim_columns($object_id, (array) $snapshot['data']['post']);
            }
        } finally {
            remove_action('_wp_put_post_revision', $collect_revision);
            while (ob_get_level() > $ob_level && ob_end_clean()) {
                // Close only the buffers this restore left open.
            }
        }

        $all_snapshotted = self::map_of(self::map_of($snapshot['data'] ?? [])['meta'] ?? []);
        $current_meta    = self::map_of(get_post_meta($object_id));
        $is_elementor    = self::is_elementor_document($all_snapshotted) || self::is_elementor_document($current_meta);

        // Only the meta keys in the footprint go back (every non-volatile
        // key for an undo point without one); keys outside it keep what they
        // hold now. Volatile keys are never written back: caches and load
        // markers are dropped so their owners rebuild them, bookkeeping stays
        // (Conflict_State::restore_plan()).
        $plan             = Conflict_State::restore_plan($all_snapshotted, is_array($meta_before_restore) ? $meta_before_restore : [], $restore_keys);
        $snapshotted_meta = $plan['restore'];
        $purged_keys      = array_values(array_diff(array_map('strval', array_keys($current_meta)), array_map('strval', array_keys($snapshotted_meta))));
        foreach ($purged_keys as $key) {
            delete_metadata('post', $object_id, $key);
        }

        // Restore snapshotted keys/values exactly as captured, without the
        // meta sanitizers filtering the stored values a second time.
        $meta_filters = self::post_meta_save_filters($object_id, array_map('strval', array_keys($snapshotted_meta)));
        Save_Filters::without($meta_filters, static function () use ($object_id, $snapshotted_meta): void {
            foreach ($snapshotted_meta as $key => $values) {
                delete_metadata('post', $object_id, $key);
                foreach ((array) $values as $v) {
                    // add_metadata() unslashes too; slash so the value lands byte-for-byte.
                    add_metadata('post', $object_id, $key, self::slash_meta_value(is_string($v) ? maybe_unserialize($v) : $v));
                }
            }
        });

        self::sync_restore_revisions($object_id, $restore_revisions, $snapshotted_meta, $purged_keys);

        // Restore taxonomy term assignments captured at snapshot time. Older
        // snapshots predating term capture simply have no 'terms' key, so
        // this is a no-op for them (backward compatible).
        foreach ((array) ($snapshot['data']['terms'] ?? []) as $taxonomy => $term_ids) {
            if (! Conflict_State::covers_terms($restore_keys, (string) $taxonomy)) {
                continue;
            }
            wp_set_object_terms($object_id, array_map('intval', (array) $term_ids), (string) $taxonomy, false);
        }

        self::restore_files($snapshot['data']['files'] ?? null);

        if ($is_elementor) {
            self::refresh_elementor_caches($object_id, $snapshotted_meta);
        }

        // Elementor Pro renders theme templates and popups from its own
        // conditions cache, not the meta just restored, so it is rebuilt
        // whenever the restore touched a template's display conditions.
        if (isset($snapshotted_meta['_elementor_conditions']) || (is_array($current_meta) && isset($current_meta['_elementor_conditions']))) {
            Elementor_Cache::rebuild_theme_conditions();
        }

        if (isset($snapshotted_meta['_fl_builder_data']) || isset($current_meta['_fl_builder_data'])) {
            Beaver_Builder_Cache::clear($object_id);
        }

        if (isset($snapshotted_meta[ Avada_Cache::STATUS_META_KEY ]) || isset($current_meta[ Avada_Cache::STATUS_META_KEY ])) {
            Avada_Cache::invalidate($object_id);
        }

        foreach (['breakdance', 'oxygen'] as $engine_builder) {
            foreach (Breakdance_Cache::data_keys($engine_builder) as $engine_key) {
                if (isset($snapshotted_meta[ $engine_key ]) || isset($current_meta[ $engine_key ])) {
                    Breakdance_Cache::regenerate($object_id, $engine_builder);
                    break;
                }
            }
        }

        // Bricks' page CSS file is rebuilt from the restored layout (issue
        // #914); its rows, editor mode included, came back with the post's meta.
        foreach ([Bricks_Cache::CONTENT_KEY, Bricks_Cache::HEADER_KEY, Bricks_Cache::FOOTER_KEY, Bricks_Cache::EDITOR_MODE_KEY] as $bricks_key) {
            if (isset($snapshotted_meta[ $bricks_key ]) || isset($current_meta[ $bricks_key ])) {
                Bricks_Cache::regenerate($object_id);
                break;
            }
        }

        // BeTheme's local style file is rebuilt from the restored layout
        // (issue #643); its rows came back with the post's meta.
        if (isset($snapshotted_meta[ BeTheme_Cache::META_KEY ]) || isset($current_meta[ BeTheme_Cache::META_KEY ])) {
            BeTheme_Cache::refresh($object_id);
        }

        foreach (Oxygen_Classic_Cache::LAYOUT_KEYS as $classic_key) {
            if (isset($snapshotted_meta[ $classic_key ]) || isset($current_meta[ $classic_key ])) {
                Oxygen_Classic_Cache::refresh($object_id);
                break;
            }
        }

        self::refresh_woocommerce_product($object_id);
        self::refresh_woocommerce_coupon($object_id);

        /**
         * Action: a post was put back by a rollback (issue #287), so code that
         * caches output derived from its content (a block suite's per-post
         * stylesheet) can rebuild it instead of serving the undone write's.
         */
        do_action('wpmcp_rollback_post_restored', $object_id);
    }

    /**
     * Drop WooCommerce's coupon lookups after a raw restore of a shop_coupon
     * post (issue #195). WooCommerce resolves a code to a coupon id through
     * an object-cache entry keyed by the code, and its own save path only
     * clears the entry for the code it is saving. A rollback of a code change
     * writes wp_posts directly, so without this the NEW code would keep
     * resolving to the coupon after it has been put back to the old one.
     * Invalidating the whole 'coupons' group is what WooCommerce itself does
     * when coupon data changes in bulk; it costs one cache prefix bump.
     *
     * No-op when WooCommerce is absent or the post is not a coupon.
     */
    private static function refresh_woocommerce_coupon(int $object_id): void
    {
        if (! class_exists('WC_Cache_Helper') || 'shop_coupon' !== get_post_type($object_id)) {
            return;
        }
        \WC_Cache_Helper::invalidate_cache_group('coupons');
    }

    /**
     * Restore a WooCommerce tax rate captured by Snapshot::capture_wc_tax_rate()
     * (issue #195): update it in place when it still exists, or re-insert it
     * at its original id when it was deleted, then put its postcode and city
     * rows back exactly.
     *
     * Every write goes through WC_Tax's own internal CRUD helpers, so the
     * 'taxes' cache group is invalidated and the woocommerce_tax_rate_added /
     * _updated actions fire exactly as they do for an edit in wp-admin. The
     * resurrection passes tax_rate_id through _insert_tax_rate(), which
     * forwards unknown keys to $wpdb->insert() unchanged; the returned id is
     * then checked, and a mismatch (the id was somehow taken) is a loud
     * Mutation_Failed rather than a "restored" rate at the wrong id.
     *
     * Restoring store tax configuration is itself a store-settings write, so,
     * like the redirect restore, it re-checks the capability the write tools
     * require instead of trusting whoever reached the rollback.
     */
    private static function apply_wc_tax_rate_snapshot(array $snapshot): void
    {
        $data = (array) ($snapshot['data'] ?? []);
        $row  = $data['rate'] ?? null;
        if (! is_array($row) || ! class_exists('WC_Tax')) {
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            throw new Mutation_Failed('Rollback refused: restoring a tax rate requires the manage_woocommerce capability.');
        }

        $tax_rate_id = (int) $snapshot['object_id'];
        if ($tax_rate_id <= 0) {
            return;
        }

        $fields = array_diff_key($row, ['tax_rate_id' => true]);
        $live   = \WC_Tax::_get_tax_rate($tax_rate_id, ARRAY_A);

        if (is_array($live) && ! empty($live)) {
            \WC_Tax::_update_tax_rate($tax_rate_id, $fields);
        } else {
            $inserted = (int) \WC_Tax::_insert_tax_rate(array_merge(['tax_rate_id' => $tax_rate_id], $fields));
            if ($inserted !== $tax_rate_id) {
                throw new Mutation_Failed(sprintf(
                    'Rollback failed to restore tax rate %d at its original id (got %d).',
                    (int) $tax_rate_id,
                    (int) $inserted
                ));
            }
        }

        \WC_Tax::_update_tax_rate_postcodes($tax_rate_id, array_map('strval', (array) ($data['postcodes'] ?? [])));
        \WC_Tax::_update_tax_rate_cities($tax_rate_id, array_map('strval', (array) ($data['cities'] ?? [])));
    }

    /**
     * Slash a meta value for add_post_meta(), strings inside objects too.
     * add_post_meta() unslashes with map_deep(), which walks object
     * properties, while wp_slash() skips objects, so a value holding objects
     * (a Beaver Builder node map is an array of stdClass) would otherwise
     * lose every backslash in those strings on restore. Identical to
     * wp_slash() for strings and arrays.
     *
     * @param mixed $value freshly unserialized, so mutating its objects is safe
     * @return mixed
     */
    private static function slash_meta_value($value)
    {
        return map_deep($value, static fn ($item) => is_string($item) ? addslashes($item) : $item);
    }

    /** Whether a post meta map (get_post_meta() shape) carries Elementor document data. */
    private static function is_elementor_document(array $meta): bool
    {
        return isset($meta['_elementor_data']) || isset($meta['_elementor_page_settings']);
    }

    /**
     * Drop Elementor's derived caches after a raw post restore.
     *
     * The meta restore above puts back whatever `_elementor_css` and render
     * cache the snapshot held, while the CSS file on disk was regenerated for
     * the content being rolled back, so the page would be served that CSS for
     * the restored data. A kit's settings feed every document's CSS, so
     * restoring the kit purges site-wide.
     */
    private static function refresh_elementor_caches(int $object_id, array $snapshotted_meta): void
    {
        Elementor_Cache::invalidate_document($object_id);

        $type = $snapshotted_meta['_elementor_template_type'][0] ?? get_post_meta($object_id, '_elementor_template_type', true);
        if ('kit' === maybe_unserialize($type)) {
            Elementor_Cache::clear_all();
        }
    }

    /**
     * Bring WooCommerce's derived data back in line after a raw post restore.
     *
     * The post path above writes wp_posts and wp_postmeta directly, which is
     * exactly right for the snapshot contract but bypasses WooCommerce's CRUD
     * layer. For a product or variation that layer maintains three things the
     * raw restore leaves stale: per-product transients (the variable parent's
     * cached variation price range among them), the wc_product_meta_lookup
     * row that sorting and filtering read, and, for a variation, the parent's
     * synced _price range and stock status. Without this, rolling back a
     * variation price change restores the variation's own meta while the
     * storefront keeps showing the un-rolled-back parent range.
     *
     * No-op when WooCommerce is absent or the post is not a product.
     */
    private static function refresh_woocommerce_product(int $object_id): void
    {
        if (! function_exists('wc_get_product') || ! class_exists('WC_Product_Data_Store_CPT')) {
            return;
        }

        $post_type = get_post_type($object_id);
        if (! in_array($post_type, ['product', 'product_variation'], true)) {
            return;
        }

        wc_delete_product_transients($object_id);
        self::refresh_woocommerce_lookup_row($object_id);

        if ('product_variation' !== $post_type) {
            // WooCommerce names a variation after its product as it reads it,
            // so an undone rename reaches the variations here.
            foreach (Creation_Targets::variations($object_id) as $variation_id) {
                clean_post_cache($variation_id);
                wc_get_product($variation_id);
            }
            return;
        }

        $parent_id = (int) wp_get_post_parent_id($object_id);
        if ($parent_id <= 0 || ! class_exists('WC_Product_Variable')) {
            return;
        }

        // sync() re-reads the children's _price rows, rewrites the parent's
        // _price range and stock status, refreshes the parent's lookup row
        // and saves the parent through the CRUD layer, which is the same path
        // a variation save() takes.
        wc_delete_product_transients($parent_id);
        \WC_Product_Variable::sync($parent_id);
    }

    /**
     * Rewrite one product's wc_product_meta_lookup row from its (restored)
     * postmeta. WooCommerce keeps update_lookup_table() protected on the data
     * store and only calls it from its own save path, which a raw meta restore
     * never goes through; the anonymous subclass is the narrowest way to reach
     * it without re-implementing the row's column mapping.
     */
    private static function refresh_woocommerce_lookup_row(int $object_id): void
    {
        $refresher = new class extends \WC_Product_Data_Store_CPT {
            public function refresh(int $id): void
            {
                $this->update_lookup_table($id, 'wc_product_meta_lookup');
            }
        };
        $refresher->refresh($object_id);
    }

    /**
     * Why the db_rows restore of $snapshot is refused, read without
     * writing, or null: the capability, the table, the primary key and
     * every captured row's columns, all checked before the first row is
     * written. Escaped as the Mutation_Failed it becomes. Asked by
     * apply_db_rows_snapshot() and by operation_decision() (wpmcp-pro#311).
     *
     * @param array<array-key, mixed> $snapshot
     */
    private static function db_rows_refusal(array $snapshot): ?string
    {
        if (! current_user_can('manage_options')) {
            return 'Rollback refused: restoring raw table rows requires the manage_options capability.';
        }
        $data = (array) ($snapshot['data'] ?? []);
        $rows = (array) ($data['rows'] ?? []);
        if ([] === $rows) {
            return null;
        }
        $table = \WPMCP\Tools\Database\Database_Guard::scoped_table(self::str_of($data['table'] ?? ''));
        if (is_wp_error($table)) {
            return 'Rollback refused: ' . esc_html($table->get_error_message());
        }
        if (\WPMCP\Tools\Database\Database_Guard::is_protected($table)) {
            return 'Rollback refused: table "' . esc_html($table) . '" is protected.';
        }
        $primary_key = array_values(array_map(static fn (mixed $c): string => self::str_of($c), (array) ($data['primary_key'] ?? [])));
        if ([] === $primary_key) {
            return 'Rollback refused: db_rows snapshot has no primary key.';
        }
        $live_columns = \WPMCP\Tools\Database\Database_Guard::columns($table);
        foreach ($primary_key as $column) {
            if (! in_array($column, $live_columns, true)) {
                return 'Rollback refused: primary-key column "' . esc_html($column) . '" is not a column of "' . esc_html($table) . '".';
            }
        }
        foreach ($rows as $row) {
            $row = (array) $row;
            foreach (array_keys($row) as $column) {
                if (! in_array((string) $column, $live_columns, true)) {
                    return 'Rollback refused: captured column "' . esc_html((string) $column) . '" is not a column of "' . esc_html($table) . '".';
                }
            }
            foreach ($primary_key as $column) {
                if (! isset($row[ $column ])) {
                    return 'Rollback refused: a captured row is missing primary-key value "' . esc_html($column) . '".';
                }
            }
        }
        return null;
    }

    /**
     * Restore the exact before-image rows captured by update-rows /
     * delete-rows (issue #82; snapshot shape documented at
     * Snapshot::capture_db_rows()).
     *
     * THE ROLLBACK PATH ITSELF PERFORMS DB WRITES, so a forged or stale
     * snapshot must never become a write primitive the write tools would
     * refuse. Everything is re-validated against the LIVE database before a
     * single row is touched:
     *  - the table must still exist (Database_Guard::valid_table() resolves
     *    the exact real name, which is then bound with %i);
     *  - the table must not be protected (users/usermeta by default) - a
     *    legitimate snapshot can never reference one, because the write
     *    tools refuse protected tables before capturing anything;
     *  - a non-empty primary key must be declared in the snapshot, and every
     *    captured row must carry a non-null value for each PK column;
     *  - every captured column name must exactly match a live column of the
     *    table (closes both column-name injection, since %i quotes an
     *    identifier but does not check that it exists, and silent schema
     *    drift: a dropped column means the promised exact restore is
     *    impossible, so fail loudly instead).
     * Any violation throws Mutation_Failed before any write happens.
     *
     * Per row, the restore is an upsert keyed on the primary key: if a row
     * exists at the captured PK it is updated back to the captured values
     * ($wpdb->update(), parameterized); if not, the full captured row -
     * INCLUDING its original PK values - is reinserted ($wpdb->insert()),
     * which is what preserves auto-increment ids across a delete + rollback.
     * (Caveat: the table's auto-increment counter itself is not rewound, so
     * ids handed out between the delete and the rollback are simply skipped.)
     *
     * Conflict detection compares the CURRENT row against what the operation
     * left behind (before-image overlaid with the update's 'set' map, or
     * absence for a delete). Any drift - a third-party edit, a vanished row,
     * a reclaimed PK - is reported via warn() but does not stop the restore:
     * the captured before-image always wins, matching the safety invariant
     * that a restored object equals its pre-mutation state exactly.
     */
    private static function apply_db_rows_snapshot(array $snapshot): void
    {
        global $wpdb;

        // Every database tool is gated at manage_options (raw table access is
        // phpMyAdmin-level power), but the rollback tools are - and must stay -
        // edit_posts, so lower-privileged identities can undo their own content
        // writes. Without this check, an edit_posts caller could mutate raw
        // tables by replaying an administrator's operation through
        // rollback-operation. Enforce the database tools' own gate here, on
        // the one snapshot type whose restore IS a raw table write.
        $refused = self::db_rows_refusal($snapshot);
        if (null !== $refused) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- db_rows_refusal() escapes what it interpolates.
            throw new Mutation_Failed($refused);
        }

        $data = (array) ($snapshot['data'] ?? []);
        $rows = (array) ($data['rows'] ?? []);
        if ([] === $rows) {
            return; // Nothing was captured, so there is nothing to restore.
        }

        $table = \WPMCP\Tools\Database\Database_Guard::scoped_table((string) ($data['table'] ?? ''));
        if (is_wp_error($table)) {
            throw new Mutation_Failed('Rollback refused: ' . esc_html($table->get_error_message()));
        }
        if (\WPMCP\Tools\Database\Database_Guard::is_protected($table)) {
            throw new Mutation_Failed('Rollback refused: table "' . esc_html($table) . '" is protected.');
        }

        $primary_key = array_values(array_map('strval', (array) ($data['primary_key'] ?? [])));
        if ([] === $primary_key) {
            throw new Mutation_Failed('Rollback refused: db_rows snapshot has no primary key.');
        }

        $live_columns = \WPMCP\Tools\Database\Database_Guard::columns($table);
        foreach ($primary_key as $column) {
            if (! in_array($column, $live_columns, true)) {
                throw new Mutation_Failed('Rollback refused: primary-key column "' . esc_html($column) . '" is not a column of "' . esc_html($table) . '".');
            }
        }

        $operation = (string) ($data['operation'] ?? '');
        $set       = (array) ($data['set'] ?? []);

        // The restore is as raw a write as the operation it undoes, so the
        // same caches are stale afterwards (issue #182): without the
        // invalidation, get_option() and friends keep serving the value the
        // rollback just overwrote. It runs in `finally` so that a
        // Mutation_Failed on a later row still invalidates the rows already
        // restored.
        $attempted = [];
        try {
            foreach ($rows as $row) {
                $row = (array) $row;

                foreach (array_keys($row) as $column) {
                    if (! in_array((string) $column, $live_columns, true)) {
                        throw new Mutation_Failed('Rollback refused: captured column "' . esc_html((string) $column) . '" is not a column of "' . esc_html($table) . '".');
                    }
                }

                $where = [];
                foreach ($primary_key as $column) {
                    if (! isset($row[ $column ])) {
                        throw new Mutation_Failed('Rollback refused: a captured row is missing primary-key value "' . esc_html($column) . '".');
                    }
                    $where[ $column ] = $row[ $column ];
                }

                $current = \WPMCP\Tools\Database\Database_Guard::before_image($table, $where, 1)[0] ?? null;
                $pk_desc = self::describe_pk($where);

                if ('delete' === $operation) {
                    if (null !== $current) {
                        self::warn("Row {$pk_desc} in \"{$table}\" was recreated after the delete; it was overwritten with the captured before-image.");
                    }
                } else {
                    if (null === $current) {
                        self::warn("Row {$pk_desc} in \"{$table}\" was deleted after the operation; the captured before-image was reinserted.");
                    } elseif (! self::row_matches($current, array_merge($row, $set))) {
                        self::warn("Row {$pk_desc} in \"{$table}\" changed after the operation; the captured before-image was restored over it.");
                    }
                }

                // Recorded before the write: a write that fails part-way may
                // still have changed the row, so it is invalidated too.
                $attempted[] = $row;

                if (null === $current) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- reinserts a captured before-image row into the Database_Guard-validated table it was deleted from; no WP API covers raw table rows.
                    if (false === $wpdb->insert($table, $row)) {
                        throw new Mutation_Failed('Rollback failed to reinsert row ' . esc_html($pk_desc) . ' into "' . esc_html($table) . '": ' . (esc_html($wpdb->last_error) ?: 'insert failed'));
                    }
                    continue;
                }

                $restore = array_diff_key($row, array_flip($primary_key));
                if ([] === $restore) {
                    continue; // PK-only table: existing row is already the before-image.
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restores a captured before-image row in the Database_Guard-validated table; undo-critical write, no WP API covers raw table rows. Not cached: the object caches over this table are invalidated right after via Database_Guard::invalidate_caches().
                if (false === $wpdb->update($table, $restore, $where)) {
                    throw new Mutation_Failed('Rollback failed to restore row ' . esc_html($pk_desc) . ' in "' . esc_html($table) . '": ' . (esc_html($wpdb->last_error) ?: 'update failed'));
                }
            }
        } finally {
            if ([] !== $attempted) {
                Database_Guard::invalidate_caches($table, ['rows' => $attempted]);
                // Lets the plugin that owns the table drop what it derives
                // from these rows, as its own save does (issue #686).
                do_action('wpmcp_rollback_db_rows_restored', $table);
            }
        }
    }

    /**
     * Undo a build-page composition (issue #57). Unlike every other snapshot
     * type, a 'page_build' snapshot records what the operation CREATED
     * (recorded after the mutation, since the ids cannot exist before it),
     * so its restore is a deletion: the created page's pre-operation state
     * was nonexistence. The menu items placed by the build go first, then
     * the page itself and the images imported for it - force-deleted, matching how resurrect() treats
     * force-deletion as the true inverse of creation.
     *
     * The page is only deleted if it is still the page the build created
     * (Page_Build_Undo::identity(): post_date_gmt, or for a draft created
     * with a floating date the post type, issue #589). A post that has
     * reclaimed the id is left untouched with a warning, with the menu
     * items, in every mode.
     *
     * A page the build created and someone published or edited since is an
     * intervening change (wpmcp-pro#326), as in the 2.1.0 conflict model:
     * the conflict check (Rollback_Conflicts::page_build_entry()) refuses a
     * strict undo before this runs, and only a forced undo a site manager
     * approved gets here with it, after the page was saved as a recovery
     * snapshot; that undo deletes it. A draft found published here without
     * a force (a publish that slipped past the conflict check) is left
     * untouched. Either way an untouched page leaves the undo point live.
     */
    private static function apply_page_build_snapshot(array $snapshot): void
    {
        self::$creation_untouched = false;
        $data    = (array) ($snapshot['data'] ?? []);
        $post_id = Page_Build_Undo::post_id($snapshot);
        $current = Page_Build_Undo::current($snapshot);

        if (null !== $current) {
            $identity = Page_Build_Undo::identity($data, $current);
            if (Page_Build_Undo::RECLAIMED === $identity) {
                self::$creation_untouched = true;
                self::warn(Page_Build_Undo::reclaimed_message($post_id));
                return;
            }
            if (Page_Build_Undo::PUBLISHED === $identity && ! isset((self::$recovery ?? [])['operations'][ 'post:' . $post_id ])) {
                self::$creation_untouched = true;
                self::warn(Page_Build_Undo::changed_message($post_id, $identity));
                return;
            }
        }

        foreach ((array) ($data['menu_item_ids'] ?? []) as $item_id) {
            $item = get_post((int) $item_id);
            if ($item && 'nav_menu_item' === $item->post_type) {
                wp_delete_post((int) $item_id, true);
            }
        }

        // The page goes first: an undo that leaves it in place leaves its
        // images too (wpmcp-pro#902).
        if (null === $current || wp_delete_post($post_id, true) instanceof \WP_Post) {
            $media_ids = Page_Build_Undo::media_ids($snapshot);
            self::imported_media()->search($media_ids);
            foreach ($media_ids as $media_id) {
                self::warn_if(self::delete_imported_media($media_id));
            }
            return;
        }
        self::$creation_untouched = true;
        self::warn("Page {$post_id} created by this build could not be deleted; it was left in place.");
    }

    /**
     * Undo a media import (issue #64: import-stock-image / upload-svg).
     * Same creation-snapshot semantics as 'page_build': the snapshot records
     * the attachment the tool CREATED, so restoring it means deleting that
     * attachment again - wp_delete_attachment(force) removes both the post
     * row and the physical files, the true inverse of the import. The same
     * post_date_gmt identity check protects an unrelated post that has since
     * reclaimed the id, and a non-attachment at the id is likewise left
     * untouched with a warning rather than destroyed.
     *
     * So is one the site uses elsewhere by now (wpmcp-pro#1186): the delete
     * is final and would take it from that other place. The undo point then
     * stays live, for when nothing uses the file any more.
     */
    private static function apply_media_import_snapshot(array $snapshot): void
    {
        self::$creation_untouched = false;
        $data     = (array) ($snapshot['data'] ?? []);
        $media_id = (int) $snapshot['object_id'];
        $current  = get_post($media_id);
        if (! $current) {
            return; // Already gone; nothing left to undo.
        }

        if ('attachment' !== $current->post_type || ($data['post_date_gmt'] ?? null) !== $current->post_date_gmt) {
            self::warn("Post {$media_id} is not the attachment this import created (the id was reclaimed); it was left untouched.");
            return;
        }

        $kept = self::delete_imported_media($media_id);
        self::warn_if($kept);
        self::$creation_untouched = null !== $kept;
    }

    private static function imported_media(): Imported_Media
    {
        return self::$imported_media ??= Imported_Media::for_site();
    }

    /** Delete a file an undone import added, or answer why it stays. Posts this undo put in the trash do not count as uses. */
    private static function delete_imported_media(int $media_id): ?string
    {
        return self::imported_media()->delete($media_id, array_map(static fn (array $post): int => $post['id'], array_values(self::$trashed)));
    }

    /**
     * Undo the creation of a WooCommerce product or variation
     * (apply-product-import). Same creation-snapshot semantics as
     * 'media_import': the snapshot names what the operation CREATED, so the
     * restore deletes it permanently through WooCommerce's CRUD layer, which
     * also clears its lookup row and caches. A created variable product takes
     * every variation under it along; a variation created under a product
     * that already existed is removed and the parent's price range and stock
     * status are re-synced from the variations that remain.
     *
     * The same post_date_gmt and post type identity check as the other
     * creation restores protects an unrelated post that has since reclaimed
     * the id: it is left untouched with a warning.
     */
    private static function apply_wc_product_create_snapshot(array $snapshot): void
    {
        $data       = (array) ($snapshot['data'] ?? []);
        $product_id = (int) $snapshot['object_id'];
        $current    = get_post($product_id);
        if (! $current) {
            return; // Already gone; nothing left to undo.
        }

        if (($data['post_type'] ?? null) !== $current->post_type || ($data['post_date_gmt'] ?? null) !== $current->post_date_gmt) {
            self::warn("Post {$product_id} is not the product this import created (the id was reclaimed); it was left untouched.");
            return;
        }
        if (! function_exists('wc_get_product')) {
            self::warn("WooCommerce is not active, so product {$product_id} created by an import was left in place.");
            return;
        }

        $children = get_posts([
            'post_type'      => 'product_variation',
            'post_parent'    => $product_id,
            'post_status'    => 'any',
            'fields'         => 'ids',
            'posts_per_page' => -1,
        ]);
        foreach ($children as $child_id) {
            $child = wc_get_product((int) $child_id);
            if ($child) {
                $child->delete(true);
            }
        }

        $product = wc_get_product($product_id);
        if ($product) {
            $product->delete(true);
        } else {
            wp_delete_post($product_id, true);
        }

        $parent_id = (int) ($data['parent_id'] ?? 0);
        if ($parent_id > 0 && class_exists('WC_Product_Variable')) {
            $parent = wc_get_product($parent_id);
            if ($parent && $parent->is_type('variable')) {
                wc_delete_product_transients($parent_id);
                \WC_Product_Variable::sync($parent_id);
            }
        }
    }

    /**
     * Post types whose creation is undone by deactivating rather than
     * trashing: the custom widget and block spec stores, where post status
     * draft is the store's own "inactive" (set-widget-status and
     * set-block-status use the same switch). A draft spec stops rendering in
     * both the dynamic and the compiled form and stays editable.
     */
    private const DEACTIVATE_ON_CREATION_ROLLBACK = ['wpmcp_widget', 'wpmcp_block'];

    /** Post types a creation undo removes instead of trashing: menu items (issue #598) and fonts (issue #712). */
    private const REMOVE_ON_CREATION_ROLLBACK = ['nav_menu_item', 'wp_font_face', 'wp_font_family'];

    /**
     * Undo a creation recorded by Post_Creation_Snapshot (create-post,
     * duplicate-post, create-custom-widget, create-custom-block; issue #192).
     *
     * Deliberately non-destructive, unlike 'page_build' and 'media_import':
     * every created post is moved to the trash, where restore-post can bring
     * it back, and a custom widget or block spec is deactivated instead,
     * unless the row is marked remove_on_rollback (import-bundle, issue #297),
     * in which case the spec is trashed like any other post. Nothing is
     * permanently deleted, except a menu item add-menu-item added (issue
     * #598), which is removed the way remove-menu-item removes one: it is a
     * link in a menu, not content, and a trashed item is listed nowhere.
     *
     * Each post gets the same identity check as the other creation restores:
     * post_type and post_date_gmt are fixed at creation, so a mismatch means
     * a different post has since reclaimed the id; it is left untouched with
     * a warning. A post that is already gone, already in the trash, or (for a
     * spec) already inactive needs nothing.
     */
    private static function apply_post_create_snapshot(array $snapshot): void
    {
        self::$creation_untouched = false;
        $created = (array) ($snapshot['data']['created'] ?? []);

        // Children first, so no trashed parent is ever left with live children.
        foreach (array_reverse($created) as $entry) {
            $post_id = (int) ($entry['post_id'] ?? 0);
            $current = $post_id > 0 ? get_post($post_id) : null;
            if (! $current) {
                continue; // Already gone; nothing left to undo.
            }

            if (($entry['post_type'] ?? null) !== $current->post_type || ($entry['post_date_gmt'] ?? null) !== $current->post_date_gmt) {
                self::$creation_untouched = true;
                self::warn(self::creation_changed_warning($post_id, (array) $entry, $current));
                continue;
            }

            // A menu item add-menu-item created is removed, the way
            // remove-menu-item and core's wp_delete_nav_menu_item() remove
            // one (issue #598): a menu item in the trash is listed nowhere
            // and only holds its menu's position. It is a link, not content.
            // Font Library posts (issue #712) go the same way: core has no
            // trash for fonts, and deleting a face takes its stored files.
            if (in_array($current->post_type, self::REMOVE_ON_CREATION_ROLLBACK, true)) {
                if (! wp_delete_post($post_id, true)) {
                    self::$creation_untouched = true;
                    self::warn("Post {$post_id} ({$current->post_type}) created by this operation could not be removed; it was left in place.");
                }
                continue;
            }

            // An import-bundle row (issue #297) asks for removal instead: its
            // specs were created inactive, so deactivating would undo nothing.
            if (empty($snapshot['data']['remove_on_rollback']) && in_array($current->post_type, self::DEACTIVATE_ON_CREATION_ROLLBACK, true)) {
                if ('draft' !== $current->post_status && 'trash' !== $current->post_status) {
                    // wp_update_post() re-saves the whole row to change the
                    // status, and its save filters (kses for a user without
                    // unfiltered_html) would rewrite the stored columns.
                    $updated = Save_Filters::without(
                        self::POST_SAVE_FILTERS,
                        static fn () => wp_update_post(['ID' => $post_id, 'post_status' => 'draft'], true)
                    );
                    if (is_wp_error($updated) || 0 === $updated) {
                        self::$creation_untouched = true;
                        self::warn("Spec {$post_id} created by this operation could not be deactivated.");
                    }
                }
                continue;
            }

            // A translation leaves its source's translation group first
            // (create-translation, issue #498), so the group is exactly as
            // it was before, not left naming a post in the trash.
            if (is_array($snapshot['data']['translation_group'] ?? null) && $post_id === (int) ($created[0]['post_id'] ?? 0)) {
                do_action('wpmcp_rollback_translation_group', ['translation' => $post_id] + $snapshot['data']['translation_group']);
            }

            if ('trash' === $current->post_status) {
                continue;
            }
            // wp_trash_post() changes the status through wp_update_post(),
            // which would run the same save filters over the whole row.
            if (! Save_Filters::without(self::POST_SAVE_FILTERS, static fn () => wp_trash_post($post_id))) {
                self::$creation_untouched = true;
                self::warn("Post {$post_id} created by this operation could not be moved to the trash; it was left in place.");
                continue;
            }
            self::$trashed[] = [ 'id' => $post_id, 'post_type' => (string) $current->post_type, 'title' => (string) $current->post_title ];
            // A trashed variation still counts in its product's stored price
            // range and stock status until WooCommerce works them out again.
            if ('product_variation' === $current->post_type) {
                self::refresh_woocommerce_product($post_id);
            }
        }
    }

    /**
     * Undo a comment creation recorded by Comment_Creation_Snapshot
     * (create-comment, reply-to-comment; issue #284). Non-destructive like
     * the post creation undo: the comment is moved to the trash, where it can
     * be restored. The identity check (post and comment_date_gmt, both fixed
     * at creation) keeps a comment that has since reclaimed the id untouched.
     */
    private static function apply_comment_create_snapshot(array $snapshot): void
    {
        $comment_id = (int) $snapshot['object_id'];
        $current    = $comment_id > 0 ? get_comment($comment_id) : null;
        if (! $current) {
            return; // Already gone; nothing left to undo.
        }

        $data = (array) ($snapshot['data'] ?? []);
        if ((int) ($data['comment_post_ID'] ?? 0) !== (int) $current->comment_post_ID || ($data['comment_date_gmt'] ?? null) !== $current->comment_date_gmt) {
            self::warn("Comment {$comment_id} is not the comment this operation created (the id was reclaimed); it was left untouched.");
            return;
        }

        if ('trash' === $current->comment_approved) {
            return;
        }
        if (! wp_trash_comment($comment_id)) {
            self::warn("Comment {$comment_id} created by this operation could not be moved to the trash; it was left in place.");
        }
    }

    /**
     * Undo a managed-redirect write (issue #128; snapshot shape documented at
     * Snapshot::capture_redirect()).
     *
     * Like the db_rows path, THE ROLLBACK ITSELF PERFORMS A RAW TABLE WRITE,
     * so it enforces the write tools' own gate here rather than inheriting
     * the rollback tools' deliberately lower edit_posts gate. Without this,
     * an edit_posts caller could add or remove site-wide redirects by
     * replaying an administrator's operation through rollback-operation.
     *
     * Two prior states are possible, and they are exactly the two an option
     * snapshot has:
     *  - the path already had a redirect: put the captured row back. If the
     *    row still exists it is overwritten in place (which is what restores
     *    a source_path that update-redirect renamed, since the id is
     *    unchanged); if it is gone, the full captured row is reinserted
     *    INCLUDING its original id, so a deleted redirect comes back as the
     *    same row rather than a copy.
     *  - the path had no redirect: the write introduced one, so whatever now
     *    owns that path is deleted.
     * A row that has since been reclaimed by a different source path is
     * reported as a warning, not silently overwritten, matching how every
     * other restore path treats a reclaimed identity.
     */
    /**
     * Restore a taxonomy term to its captured state.
     *
     * Three cases, mirroring apply_redirect_snapshot():
     *  - the term did not exist at capture time: delete whatever now holds
     *    that (taxonomy, slug), which undoes a create-term;
     *  - the term existed and still does: overwrite its fields and meta;
     *  - the term existed and is gone: resurrect it at its ORIGINAL term_id,
     *    because post-to-term relationships are stored by term_taxonomy_id
     *    and a term that comes back with a fresh id is silently detached from
     *    every post that was filed under it.
     *
     * Deleting a term is not routed through wp_delete_term() in the
     * "undo a create" case only when the term is the taxonomy default; that
     * would move posts to a replacement term, which is a second mutation the
     * user never asked for. It is reported instead.
     */
    private static function apply_term_snapshot(array $snapshot): void
    {
        if (! current_user_can('manage_categories')) {
            throw new Mutation_Failed('Rollback refused: restoring a term requires the manage_categories capability.');
        }

        $data     = (array) ($snapshot['data'] ?? []);
        $taxonomy = (string) ($data['taxonomy'] ?? '');
        $slug     = (string) ($data['slug'] ?? '');

        if ('' === $taxonomy || ! taxonomy_exists($taxonomy)) {
            self::warn(sprintf('Taxonomy "%s" no longer exists, so its term could not be restored.', $taxonomy));
            return;
        }

        $captured = is_array($data['term'] ?? null) ? (array) $data['term'] : null;

        if (empty($data['existed'])) {
            $current = get_term_by('slug', $slug, $taxonomy);
            if ($current instanceof \WP_Term) {
                wp_delete_term($current->term_id, $taxonomy);
            }
            return;
        }

        if (null === $captured) {
            return;
        }

        $term_id = (int) ($captured['term_id'] ?? 0);
        if ($term_id <= 0) {
            return;
        }

        // Something else may have taken the captured slug since the
        // operation. Restoring onto it would fail the taxonomy's unique-slug
        // rule, so the squatter is cleared first, exactly as the redirect
        // path does for its UNIQUE source_path.
        $holder = get_term_by('slug', $slug, $taxonomy);
        if ($holder instanceof \WP_Term && (int) $holder->term_id !== $term_id) {
            self::warn(sprintf(
                'Term slug "%s" in %s had been taken by term #%d since the operation; it was removed so the captured term could be restored.',
                $slug,
                $taxonomy,
                (int) $holder->term_id
            ));
            wp_delete_term((int) $holder->term_id, $taxonomy);
        }

        $was_missing = null === get_term($term_id, $taxonomy);

        if ($was_missing) {
            self::resurrect_term($term_id, $taxonomy, $captured);
        } else {
            $fields = wp_slash([
                'name'        => (string) ($captured['name'] ?? ''),
                'slug'        => $slug,
                'description' => (string) ($captured['description'] ?? ''),
                'parent'      => (int) ($captured['parent'] ?? 0),
            ]);
            // The name and description go back as captured, not through
            // their save filters again. The slug keeps its filters: it is
            // stored sanitized and must stay unique.
            $filters = [
                'pre_term_name',
                'pre_term_description',
                "pre_{$taxonomy}_name",
                "pre_{$taxonomy}_description",
            ];
            Save_Filters::without($filters, static fn () => wp_update_term($term_id, $taxonomy, $fields));
            clean_term_cache([$term_id], $taxonomy);
        }

        self::restore_term_meta($term_id, (array) ($data['meta'] ?? []));

        // Only a resurrection needs the relationships rebuilt: an in-place
        // update never removed them, and re-adding them there would fight
        // with assignments made after the operation.
        if ($was_missing) {
            self::restore_term_objects($term_id, $taxonomy, $data);
            // Then what the delete changed around the term (Term_Restore).
            foreach (Term_Restore::after_refile($term_id, $taxonomy, $data) as $warning) {
                self::warn($warning);
            }
        }
    }

    /**
     * Refile the objects that were assigned to a term before it was deleted.
     *
     * wp_delete_term() removes the wp_term_relationships rows along with the
     * term, so without this a restored term comes back empty: correct-looking
     * in wp-admin, and silently detached from all of its content.
     */
    private static function restore_term_objects(int $term_id, string $taxonomy, array $data): void
    {
        $objects = array_map('intval', (array) ($data['objects'] ?? []));

        foreach ($objects as $object_id) {
            if ($object_id > 0) {
                wp_set_object_terms($object_id, [$term_id], $taxonomy, true);
            }
        }

        if (! empty($data['objects_truncated'])) {
            self::warn(sprintf(
                'Term %d held more than %d objects when it was captured; the %d most recent were reattached and the rest were not.',
                $term_id,
                \WPMCP\Safety\Snapshot::MAX_TERM_OBJECTS,
                count($objects)
            ));
        }

        // Only with an object refiled: an empty list reaches
        // clean_term_cache() as "term_taxonomy_id IN ()", a SQL error.
        if ([] !== $objects) {
            wp_update_term_count_now([$term_id], $taxonomy);
        }
    }

    /**
     * Re-insert a deleted term at its original term_id.
     *
     * wp_insert_term() always allocates a new id, so the row goes in
     * directly. term_taxonomy_id is likewise preserved: it is the column
     * wp_term_relationships joins on, so reusing it is what actually
     * reattaches the posts rather than merely recreating a same-named term.
     */
    private static function resurrect_term(int $term_id, string $taxonomy, array $captured): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restoring a deleted term at its original id; no core API preserves term_id or term_taxonomy_id. Not cached: clean_term_cache() runs once both rows are back.
        $wpdb->insert($wpdb->terms, [
            'term_id'    => $term_id,
            'name'       => (string) ($captured['name'] ?? ''),
            'slug'       => (string) ($captured['slug'] ?? ''),
            'term_group' => (int) ($captured['term_group'] ?? 0),
        ]);

        $term_taxonomy_id = (int) ($captured['term_taxonomy_id'] ?? 0);
        $row              = [
            'term_id'     => $term_id,
            'taxonomy'    => $taxonomy,
            'description' => (string) ($captured['description'] ?? ''),
            'parent'      => (int) ($captured['parent'] ?? 0),
            'count'       => (int) ($captured['count'] ?? 0),
        ];
        if ($term_taxonomy_id > 0) {
            $row['term_taxonomy_id'] = $term_taxonomy_id;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above; term_taxonomy_id is what wp_term_relationships joins on. clean_term_cache() below invalidates.
        $wpdb->insert($wpdb->term_taxonomy, $row);

        clean_term_cache([$term_id], $taxonomy);
    }

    /** Replace a term's meta with the captured map. */
    private static function restore_term_meta(int $term_id, array $meta): void
    {
        $existing = get_term_meta($term_id);
        if (is_array($existing)) {
            foreach (array_keys($existing) as $key) {
                delete_term_meta($term_id, (string) $key);
            }
        }

        foreach ($meta as $key => $values) {
            foreach ((array) $values as $value) {
                add_term_meta($term_id, (string) $key, self::slash_meta_value(maybe_unserialize($value)));
            }
        }
    }

    /**
     * Undo one stored PHP snippet write (issue #85; snapshot shape
     * documented at Snapshot::capture_php_snippet()).
     *
     * manage_options is required for the same reason the redirect path
     * requires it: the store holds PHP source, and restoring a record is a
     * site-administration action, not a content edit.
     *
     * Two cases, and only the one captured record is touched either way, so
     * snippets created or edited after this operation survive the rollback:
     *  - the id existed: put the captured record back, with ONE deliberate
     *    departure from verbatim, below.
     *  - the id did not exist: the write created it, so remove it.
     *
     * THE STATUS FLAG IS NEVER RESTORED AS ACTIVE. rollback-operation and
     * rollback-session are not in Opt_In_Gates and do not consult the PHP
     * execution gate, the license check, the governance toggle or the
     * identity scope of activate-php-snippet, and write no activation entry
     * to the governance trail. Restoring a captured status='active'
     * would make an undo a second, ungoverned door to activation (undo a
     * deactivate-php-snippet, or an update that forced the snippet back to
     * inactive, and the snippet is armed again). An open exec gate is not
     * enough either, since it is only one part of that contract, so the
     * restore is unconditionally INACTIVE. Every other field is restored
     * exactly, and re-activation goes
     * back through activate-php-snippet. This does not depend on "nothing
     * executes from the status flag yet", which stops being true the moment
     * the documented executor lands.
     */
    private static function apply_php_snippet_snapshot(array $snapshot): void
    {
        if (! current_user_can('manage_options')) {
            throw new Mutation_Failed('Rollback refused: restoring a stored PHP snippet requires the manage_options capability.');
        }

        $data = (array) ($snapshot['data'] ?? []);
        $id   = (string) ($data['id'] ?? '');
        if ('' === $id) {
            return;
        }

        if (empty($data['existed'])) {
            \WPMCP\Tools\Code\Php_Snippet_Store::delete($id);
            return;
        }

        $record = $data['record'] ?? null;
        if (! is_array($record)) {
            throw new Mutation_Failed('Rollback refused: the captured PHP snippet record is missing or malformed.');
        }

        // Restore under the key the record was captured under, which is what
        // every snippet tool resolves it by. A record whose own id field had
        // drifted would otherwise be written to a second, ghost key while the
        // real one stayed as the undone write left it.
        $record['id']     = $id;
        $record['status'] = \WPMCP\Tools\Code\Php_Snippet_Store::STATUS_INACTIVE;

        \WPMCP\Tools\Code\Php_Snippet_Store::save($record);
    }

    private static function apply_redirect_snapshot(array $snapshot): void
    {
        if (! current_user_can('manage_options')) {
            throw new Mutation_Failed('Rollback refused: restoring a managed redirect requires the manage_options capability.');
        }

        $data   = (array) ($snapshot['data'] ?? []);
        $source = (string) ($data['source_path'] ?? '');
        if ('' === $source) {
            return;
        }

        if (empty($data['existed'])) {
            \WPMCP\Tools\Redirects\Redirect_Store::delete_by_source($source);
            return;
        }

        $row = (array) ($data['row'] ?? []);
        $id  = (int) ($row['id'] ?? 0);
        if ($id <= 0) {
            return;
        }

        $current = \WPMCP\Tools\Redirects\Redirect_Store::get($id);
        if (null === $current) {
            \WPMCP\Tools\Redirects\Redirect_Store::insert_raw($row);
            return;
        }

        // Restoring the captured source_path onto this id would collide with
        // the UNIQUE key if some other row has taken that path in the
        // meantime. Clear the squatter first: it is either the row this
        // operation created (create-redirect on a path that was later
        // re-pointed) or a third-party duplicate that cannot coexist with the
        // state we promised to restore.
        $holder = \WPMCP\Tools\Redirects\Redirect_Store::find_by_source($source);
        if (null !== $holder && $holder['id'] !== $id) {
            self::warn(sprintf(
                'Redirect source "%s" had been taken by redirect #%d since the operation; it was removed so the captured redirect could be restored.',
                $source,
                $holder['id']
            ));
            \WPMCP\Tools\Redirects\Redirect_Store::delete($holder['id']);
        }

        \WPMCP\Tools\Redirects\Redirect_Store::overwrite($id, $row);
    }

    /**
     * Undo an Elementor v4 global classes write (issue #132: create / update /
     * delete / reorder a Class Manager entry).
     *
     * Unlike every other Elementor edit, the class set is not a single post:
     * since Elementor 4.2 each class is its own post while order and labels
     * live on the kit, so the snapshot captures the WHOLE prior class set
     * (items + order) and the undo replays it through Elementor's repository,
     * which computes the create/update/delete diff. That restores an edited
     * class, resurrects a deleted one and puts the order back in a single
     * step.
     *
     * The repository call is made here rather than through the Elementor tool
     * layer on purpose: the safety layer must be able to restore without
     * depending on the tool that wrote. If Elementor is no longer present the
     * snapshot cannot be applied, which is warned about rather than silently
     * treated as a successful rollback.
     */
    private static function apply_elementor_global_classes_snapshot(array $snapshot): void
    {
        $data       = (array) ($snapshot['data'] ?? []);
        $repository = '\\Elementor\\Modules\\GlobalClasses\\Global_Classes_Repository';

        if (! class_exists($repository) || ! is_callable([$repository, 'make'])) {
            self::warn('Elementor global classes cannot be restored: Elementor 4.0+ is no longer available on this site.');
            return;
        }

        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $order = is_array($data['order'] ?? null) ? array_values($data['order']) : [];

        try {
            call_user_func([$repository, 'make'])->put($items, $order);
        } catch (\Throwable $e) {
            self::warn('Elementor refused the global classes restore: ' . $e->getMessage());
        }

        // Class styles are compiled into generated CSS across the site.
        Elementor_Cache::clear_all();
    }

    /**
     * Undo an Elementor 4 global variables write (create / update / delete a
     * design token).
     *
     * Elementor keeps every variable in one JSON record on the kit and bumps a
     * watermark on each save, so replaying the change through its service
     * could never reproduce the prior record. The snapshot holds the record's
     * raw bytes instead (or that there was none), and the undo puts exactly
     * those back, which also revives a soft-deleted variable. The generated
     * CSS is cleared so the restored tokens render on the next view.
     */
    private static function apply_elementor_global_variables_snapshot(array $snapshot): void
    {
        $data   = (array) ($snapshot['data'] ?? []);
        $kit_id = (int) ($data['kit_id'] ?? $snapshot['object_id'] ?? 0);

        if ($kit_id <= 0 || ! get_post($kit_id)) {
            self::warn('Elementor global variables cannot be restored: the kit they belonged to no longer exists.');
            return;
        }

        // Written here, not through the Elementor tool layer, so the safety
        // layer can restore without depending on the tool that wrote.
        if (! empty($data['exists'])) {
            update_post_meta($kit_id, '_elementor_global_variables', wp_slash((string) ($data['raw'] ?? '')));
        } else {
            delete_post_meta($kit_id, '_elementor_global_variables');
        }
        clean_post_cache($kit_id);

        Elementor_Cache::clear_all();
    }

    /**
     * Restore one piece of ACF structure (issue #291) to its captured tree:
     * the field group, ACF post type or ACF taxonomy post plus every acf-field
     * post beneath it. Posts under the key now that were not captured (a new
     * group, or a field an update added) are deleted; every captured post is
     * restored through the ordinary post path, which updates in place or
     * resurrects a force-deleted field at its original ID. ACF's own caches
     * for every touched key are flushed afterwards, since the restore writes
     * rows underneath ACF rather than through it.
     *
     * Restoring structure needs the capability ACF itself demands for editing
     * it, so rollback cannot become a way around ACF's own admin gate.
     */
    private static function apply_acf_structure_snapshot(array $snapshot): void
    {
        $capability = function_exists('acf_get_setting') ? (string) acf_get_setting('capability') : 'manage_options';
        if (! current_user_can('' === $capability ? 'manage_options' : $capability)) {
            throw new Mutation_Failed(esc_html(sprintf('Rollback refused: restoring ACF structure requires the %s capability.', $capability)));
        }

        $data     = (array) ($snapshot['data'] ?? []);
        $key      = (string) ($data['key'] ?? $snapshot['object_id']);
        $captured = (array) ($data['posts'] ?? []);

        $root    = Snapshot::acf_structure_root_id($key);
        $current = null === $root ? [] : Snapshot::acf_structure_tree($root);
        $touched = [];
        foreach ($current as $id) {
            $touched[ $id ] = get_post($id, ARRAY_A);
        }

        // Children first, so a parent is never deleted with live children.
        foreach (array_reverse($current) as $id) {
            if (! isset($captured[ (string) $id ])) {
                wp_delete_post($id, true);
            }
        }

        foreach ($captured as $id => $post_data) {
            self::apply_snapshot([
                'object_type' => 'post',
                'object_id'   => (int) $id,
                'data'        => (array) $post_data,
            ]);
            $touched[ (int) $id ] = (array) ($post_data['post'] ?? []);
        }

        self::flush_acf_caches(array_filter($touched));
    }

    /** Drop ACF's stores and cached lookups for every restored or removed structure post. */
    private static function flush_acf_caches(array $rows): void
    {
        if (! function_exists('acf_flush_field_cache')) {
            return;
        }
        foreach ($rows as $row) {
            $type = (string) ($row['post_type'] ?? '');
            $key  = (string) ($row['post_name'] ?? '');
            if ('acf-field' === $type) {
                acf_flush_field_cache([
                    'key'    => $key,
                    'name'   => (string) ($row['post_excerpt'] ?? ''),
                    'parent' => (int) ($row['post_parent'] ?? 0),
                ]);
            } elseif (in_array($type, Snapshot::ACF_STRUCTURE_POST_TYPES, true) && function_exists('acf_flush_internal_post_type_cache')) {
                acf_flush_internal_post_type_cache([ 'key' => $key ], $type);
            }
        }
        foreach ([ 'fields', 'field-groups', 'post-types', 'taxonomies' ] as $store) {
            $instance = acf_get_store($store);
            if ($instance) {
                $instance->reset();
            }
        }
    }

    /**
     * Restore every option an option_set snapshot captured (issue #285), each
     * the way apply_option_snapshot() restores one: the captured value goes
     * back, or the option is deleted when the write created it.
     */
    private static function apply_option_set_snapshot(array $snapshot): void
    {
        foreach ((array) ($snapshot['data']['options'] ?? []) as $name => $state) {
            $state = (array) $state;
            if (! empty($state['existed'])) {
                update_option((string) $name, $state['value'] ?? null);
            } else {
                delete_option((string) $name);
            }
        }
        self::options_restored(array_map('strval', array_keys((array) ($snapshot['data']['options'] ?? []))));
    }

    /**
     * Restore the option rows an ACF options page write touched (issue #291):
     * rows under the captured field names that the write added are deleted,
     * and every captured row gets its captured value back. The in-request
     * value store is reset so a later get_field() in the same request reads
     * the restored rows instead of ACF's memo of the undone ones.
     */
    private static function apply_acf_options_snapshot(array $snapshot): void
    {
        $data    = (array) ($snapshot['data'] ?? []);
        $post_id = (string) ($data['post_id'] ?? '');
        $names   = array_map('strval', (array) ($data['names'] ?? []));
        $rows    = (array) ($data['rows'] ?? []);

        foreach (Snapshot::acf_option_names($post_id, $names) as $name) {
            if (! array_key_exists($name, $rows)) {
                delete_option($name);
            }
        }
        foreach ($rows as $name => $value) {
            update_option((string) $name, $value);
        }

        if (function_exists('acf_get_store')) {
            $values = acf_get_store('values');
            if ($values) {
                $values->reset();
            }
        }
    }

    /**
     * Undo a create-child-theme scaffold (see Snapshot::capture_theme_scaffold()).
     *
     * Only the scaffold's own files are touched: each is put back to its
     * captured bytes, or deleted when it did not exist before. The directory
     * is removed only when the scaffold created it AND nothing else has been
     * added to it since; anything a person added afterwards is left in place
     * with a warning, never deleted as collateral.
     *
     * A scaffold that is currently the active theme (or the parent of it) is
     * left alone with a warning: deleting the active theme's files would take
     * the front end down, which is the opposite of what an undo is for.
     * Switch themes first (itself an undoable operation), then roll back.
     */
    private static function apply_theme_scaffold_snapshot(array $snapshot): void
    {
        $data = (array) ($snapshot['data'] ?? []);
        $slug = (string) ($data['slug'] ?? '');

        if ('' === $slug || sanitize_key($slug) !== $slug) {
            self::warn('Child theme scaffold cannot be restored: the snapshot carries no valid theme slug.');
            return;
        }

        $dir = trailingslashit(get_theme_root()) . $slug;
        if (is_link($dir)) {
            self::warn(sprintf('Child theme "%s" was not rolled back: its directory is now a symlink.', $slug));
            return;
        }
        if (! is_dir($dir)) {
            if (! empty($data['dir_existed'])) {
                self::warn(sprintf('Child theme "%s" was not rolled back: its directory no longer exists.', $slug));
            }
            return;
        }
        if (get_stylesheet() === $slug || get_template() === $slug) {
            self::warn(sprintf('Child theme "%s" is the active theme, so its files were left in place. Switch to another theme, then roll back again.', $slug));
            return;
        }

        $fs        = self::direct_filesystem();
        $too_large = (array) ($data['too_large'] ?? []);
        foreach (Snapshot::THEME_SCAFFOLD_FILES as $file) {
            $path = $dir . '/' . $file;
            if (in_array($file, $too_large, true)) {
                self::warn(sprintf('Child theme "%s": %s was too large to capture and was left as it is.', $slug, $file));
                continue;
            }
            if (is_link($path)) {
                self::warn(sprintf('Child theme "%s": %s is now a symlink and was left as it is.', $slug, $file));
                continue;
            }
            $before = $data['files'][ $file ] ?? null;
            if (null === $before) {
                if (is_file($path)) {
                    $fs->delete($path);
                }
                continue;
            }
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decodes the file bytes Snapshot::capture_theme_scaffold() encoded, not obfuscation.
            $bytes = base64_decode((string) $before, true);
            if (false === $bytes || ! $fs->put_contents($path, $bytes, 0644)) {
                self::warn(sprintf('Child theme "%s": %s could not be restored.', $slug, $file));
            }
        }

        if (empty($data['dir_existed'])) {
            $left = array_diff((array) scandir($dir), ['.', '..']);
            if ([] === $left) {
                $fs->rmdir($dir);
            } else {
                self::warn(sprintf('Child theme "%s": the scaffold files were removed, but the directory was kept because it holds files the scaffold did not create.', $slug));
            }
        }

        // WP_Theme caches parsed headers per directory, and
        // wp_clean_themes_cache() only flushes themes it still finds on disk,
        // so the removed child's own entry is dropped explicitly first;
        // otherwise wp_get_theme() keeps reporting it as installed.
        wp_get_theme($slug)->cache_delete();
        wp_clean_themes_cache();
    }

    /**
     * Undo install-package-from-zip (see Snapshot::capture_package_install()).
     *
     * A fresh install is removed. A replaced package is put back from the
     * archive File_Backup::backup_directory() took of its prior directory,
     * and only when that archive still exists: without it the current
     * version is left alone with a warning, because deleting it would leave
     * less than either version.
     *
     * A fresh install that is now active (the plugin, or the theme or its
     * parent) is left in place with a warning, like a child-theme scaffold:
     * deleting live code is the opposite of what an undo is for. Deactivate
     * or switch first (both undoable), then roll back again.
     */
    private static function apply_package_install_snapshot(array $snapshot): void
    {
        $data = (array) ($snapshot['data'] ?? []);
        $type = (string) ($data['type'] ?? '');
        $slug = (string) ($data['slug'] ?? '');

        if (! in_array($type, ['plugin', 'theme'], true) || 1 !== preg_match(Snapshot::PACKAGE_SLUG_PATTERN, $slug)) {
            self::warn('Package install cannot be rolled back: the snapshot carries no valid package.');
            return;
        }

        $label = sprintf('%s "%s"', 'theme' === $type ? 'Theme' : 'Plugin', $slug);
        $dir   = trailingslashit('theme' === $type ? get_theme_root() : WP_PLUGIN_DIR) . $slug;
        if (is_link($dir)) {
            self::warn(sprintf('%s was not rolled back: its directory is now a symlink.', $label));
            return;
        }

        $fs = self::direct_filesystem();

        if (empty($data['existed'])) {
            if (! is_dir($dir)) {
                return;
            }
            if (self::package_is_active($type, $slug)) {
                self::warn(sprintf('%s is active, so it was left in place. Deactivate it (or switch themes), then roll back again.', $label));
                return;
            }
            if (! $fs->delete($dir, true)) {
                self::warn(sprintf('%s could not be removed.', $label));
            }
            self::clean_package_caches($type, $slug);
            return;
        }

        if (! empty($data['was_empty'])) {
            if (is_dir($dir)) {
                $fs->delete($dir, true);
            }
            wp_mkdir_p($dir);
            self::clean_package_caches($type, $slug);
            return;
        }

        $backup = (string) ($data['backup_operation_id'] ?? '');
        if ('' === $backup || ! File_Backup::has_directory_backup($backup)) {
            self::warn(sprintf('%s was not rolled back: the backup of its previous version is no longer available.', $label));
            return;
        }

        if (is_dir($dir) && ! $fs->delete($dir, true)) {
            self::warn(sprintf('%s could not be removed, so its previous version was not restored.', $label));
            return;
        }
        if (! File_Backup::restore_directory($backup, $dir)) {
            self::warn(sprintf('%s: its previous version could not be fully restored.', $label));
        }
        self::clean_package_caches($type, $slug);
    }

    /** Whether the plugin in $slug (any file of it) or the theme $slug is live. */
    private static function package_is_active(string $type, string $slug): bool
    {
        if ('theme' === $type) {
            return get_stylesheet() === $slug || get_template() === $slug;
        }

        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        wp_clean_plugins_cache(false);
        foreach (array_keys(get_plugins('/' . $slug)) as $file) {
            if (is_plugin_active($slug . '/' . $file)) {
                return true;
            }
        }
        return false;
    }

    private static function clean_package_caches(string $type, string $slug): void
    {
        if ('theme' === $type) {
            wp_get_theme($slug)->cache_delete();
            wp_clean_themes_cache();
            return;
        }
        if (! function_exists('wp_clean_plugins_cache')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        wp_clean_plugins_cache(false);
    }

    /**
     * A direct-method WP_Filesystem for the theme scaffold restore. Plugin
     * Check promotes WordPress.WP.AlternativeFunctions to an error, so file
     * writes and deletes go through WP_Filesystem; the direct transport is
     * used explicitly because a rollback cannot stop to prompt for FTP
     * credentials, and the scaffold being undone was written the same way.
     */
    private static function direct_filesystem(): \WP_Filesystem_Direct
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        return new \WP_Filesystem_Direct(null);
    }

    /** Human-readable "pk=value" description of a row's primary-key values, for warnings and errors. */
    private static function describe_pk(array $where): string
    {
        $parts = [];
        foreach ($where as $column => $value) {
            $parts[] = $column . '=' . (is_scalar($value) ? (string) $value : wp_json_encode($value));
        }
        return '(' . implode(', ', $parts) . ')';
    }

    /**
     * Loose column-wise equality between a live DB row and an expected state.
     * MySQL hands every value back as a string (or null), while the expected
     * side mixes captured strings with raw tool-arg values (ints, bools), so
     * both sides are compared as strings, with null only ever equal to null.
     * Only columns present in $expected are compared. False mismatches (e.g.
     * float formatting) merely produce a spurious warning, never a failure.
     */
    private static function row_matches(array $current, array $expected): bool
    {
        foreach ($expected as $column => $value) {
            $live = $current[ $column ] ?? null;
            if (null === $value || null === $live) {
                if ($value !== $live) {
                    return false;
                }
                continue;
            }
            if ((string) $live !== (string) $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Restore an attachment's backed-up physical files, when present. Only
     * a snapshot of an attachment's files carries a 'files' entry
     * (['operation_id' => ..., 'manifest' => [original_abs_path => stored_filename]]);
     * every other snapshot has no such key, making this a no-op for them.
     * An optional 'created' list names files the operation wrote beside the
     * originals (optimize-media's WebP/AVIF copies), which are deleted.
     */
    private static function restore_files(?array $files): void
    {
        if (empty($files['manifest']) || empty($files['operation_id'])) {
            return;
        }
        File_Backup::restore((string) $files['operation_id'], (array) $files['manifest']);
        File_Backup::remove_created((array) ($files['created'] ?? []), (array) $files['manifest']);
    }

    /**
     * Re-insert a force-deleted post at its original ID and restore its
     * comments. wp_insert_post() only honors 'import_id' when that ID is
     * still free; on a collision it silently returns a new auto-increment
     * ID instead of the one we asked for. Since a wrong-ID "restore" would
     * violate the safety guarantee (the caller thinks operation X was
     * undone, but a different post now exists at a different ID and the
     * original ID is still missing/occupied by someone else), that case is
     * treated as a hard failure rather than silently accepted.
     */
    private static function resurrect(int $object_id, array $post_columns, array $comments): void
    {
        $postarr = wp_slash(array_merge(['import_id' => $object_id], self::restore_columns($post_columns, true)));
        $result  = Save_Filters::without(self::POST_SAVE_FILTERS, static fn () => wp_insert_post($postarr, true));

        if (is_wp_error($result)) {
            throw new Mutation_Failed('Rollback failed to resurrect post ' . (int) $object_id . ': ' . esc_html($result->get_error_message()));
        }

        $new_id = (int) $result;
        if ($new_id !== $object_id) {
            // WordPress ignored import_id and inserted a copy at a new ID.
            // A failed restore must leave nothing behind (issue #984: a
            // duplicate form action is a second notification), so the copy
            // goes before the failure is reported.
            if ($new_id > 0) {
                wp_delete_post($new_id, true);
            }
            throw new Mutation_Failed(
                'Rollback could not resurrect post ' . (int) $object_id . ' at its original ID '
                . '(import_id collision; WordPress inserted it as post ' . (int) $new_id . ' instead). '
                . 'The site no longer has a free slot for the original ID, so the restore was aborted.'
            );
        }

        self::restore_comments($object_id, $comments);
    }

    /**
     * Recreate the comments (and their commentmeta) captured for a
     * force-deleted post. wp_insert_comment() always assigns a fresh
     * auto-increment comment_ID (WordPress core has no "import_id"
     * equivalent for comments), so original comment IDs are not preserved;
     * the content, author, dates, and thread association with the post are.
     */
    private static function restore_comments(int $post_id, array $comments): void
    {
        if (self::$blank_commenter_data) {
            $exact    = $comments;
            $comments = array_map(static fn ($c) => is_array($c) ? Snapshot::redact_comment($c, '') : $c, $comments);
            if ($comments !== $exact) {
                self::warn(sprintf(
                    'post %d restored, but its comments came back with the commenter email, IP and user agent blank: restoring those exactly requires the "moderate_comments" capability.',
                    $post_id
                ));
            }
        }
        foreach ($comments as $comment) {
            $meta = $comment['meta'] ?? [];
            unset($comment['comment_ID'], $comment['meta']);
            $comment['comment_post_ID'] = $post_id;

            $new_comment_id = wp_insert_comment(wp_slash($comment));
            if (! $new_comment_id) {
                continue;
            }

            foreach ((array) $meta as $key => $values) {
                foreach ((array) $values as $v) {
                    add_comment_meta($new_comment_id, $key, self::slash_meta_value(maybe_unserialize($v)));
                }
            }
        }
    }
}
