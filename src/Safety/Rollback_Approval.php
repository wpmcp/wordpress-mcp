<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Admin\Management_Access;
use WPMCP\Auth\Bearer_Auth;
use WPMCP\Auth\Client_Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Human approval for a forced rollback (wpmcp-pro#225).
 *
 * A forced rollback overwrites changes made after the operation (a person's
 * edit in an editor, another plugin's write). An agent cannot authorize that
 * by itself under the default configuration:
 *
 * 1. The agent asks for mode "force". The server records a pending approval
 *    bound to this site, the requesting user and MCP client, the action
 *    (operation or session) and its id, every conflicting object with its
 *    current hash, and every undo point it would apply. Nothing is restored.
 * 2. A person approves it in wp-admin (a cookie session with a nonce and
 *    the WPMCP management capability; no MCP or REST credential can reach
 *    that handler). Approval turns it into a single-use authorization that
 *    expires after APPROVED_TTL seconds.
 * 3. The agent repeats the call with the approval_id. With the locks of
 *    every object held and conflicts rechecked, the authorization is checked
 *    against the binding computed now (a further change since approval is a
 *    mismatch) and consumed with one conditional DELETE, so a replay or a
 *    concurrent second use finds nothing.
 *
 * Records are options under PREFIX, carry an HMAC keyed with the site's auth
 * salt, and the prefix is locked against the generic option tools
 * (Option_Guard), so neither an option write nor a tampered row yields an
 * approval.
 *
 * Unattended automation may instead hold the separate wpmcp_force_rollback
 * capability, granted explicitly to a user or role. No role has it by
 * default, manage_options does not imply it, and a super admin does not get
 * it implicitly (the check reads the user's own capability list, not
 * has_cap()). A read-only connection can never force.
 *
 * The restore of an undo point recorded by released 2.0.x, which has no
 * conflict fingerprint (Rollback_Conflicts::LEGACY), goes through exactly
 * this approval too: the binding then carries each legacy object's state
 * and the differences the restore would make, so the approval is for that
 * preview and is refused if the object changed after it.
 */
final class Rollback_Approval
{
    public const PREFIX = 'wpmcp_rollback_approval_';

    /** The capability that lets automation force without a per-call approval. */
    public const CAPABILITY = 'wpmcp_force_rollback';

    /** Seconds a pending request waits for a person. */
    public const PENDING_TTL = 3600;

    /** Seconds an approved authorization stays usable. */
    public const APPROVED_TTL = 600;

    /** Clock override for tests. */
    private static ?int $now = null;

    public static function set_clock_for_tests(?int $timestamp): void
    {
        self::$now = $timestamp;
    }

    /**
     * Record a pending approval for a forced rollback.
     *
     * @param array<string, mixed> $binding Rollback_Conflicts::binding().
     * @return array<string, mixed> The stored record.
     */
    public static function request(string $action, string $target, array $binding): array
    {
        $record = [
            'id'        => wp_generate_uuid4(),
            'action'    => $action,
            'target'    => $target,
            'binding'   => $binding,
            'user_id'   => get_current_user_id(),
            'client_id' => Bearer_Auth::current_client_id(),
            'site'      => self::site(),
            'status'    => 'pending',
            'created'   => self::now(),
            'expires'   => self::now() + self::PENDING_TTL,
        ];
        $record['mac'] = self::mac($record);
        add_option(self::PREFIX . $record['id'], $record, '', false);

        return $record;
    }

    /**
     * Approve a pending request as $approver (the wp-admin handler's user).
     */
    public static function approve(string $id, int $approver): bool|\WP_Error
    {
        if (! user_can($approver, Management_Access::CAPABILITY)) {
            return new \WP_Error('rollback_force_approval_forbidden', 'Only a WPMCP site manager can approve a forced rollback.', [ 'status' => 403 ]);
        }
        $record = self::find($id);
        if (null === $record || 'pending' !== $record['status']) {
            return new \WP_Error('rollback_force_approval_missing', 'No pending forced-rollback request has this id.', [ 'status' => 404 ]);
        }
        if (self::int($record['expires']) < self::now()) {
            self::delete($id);
            return new \WP_Error('rollback_force_approval_expired', 'This forced-rollback request expired before it was approved. The agent must ask again.', [ 'status' => 410 ]);
        }
        $old                   = $record;
        $record['status']      = 'approved';
        $record['approved_by'] = $approver;
        $record['approved_at'] = self::now();
        $record['expires']     = self::now() + self::APPROVED_TTL;
        $record['mac']         = self::mac($record);
        if (! self::swap($id, $old, $record)) {
            return new \WP_Error('rollback_force_approval_missing', 'This forced-rollback request changed while it was being approved. Reload and try again.', [ 'status' => 409 ]);
        }
        Rollback_Audit::record('approved', $record);

        return true;
    }

    /** Drop a request (deny, or a site manager clearing it). */
    public static function deny(string $id, int $approver): bool
    {
        if (! user_can($approver, Management_Access::CAPABILITY)) {
            return false;
        }
        $record = self::find($id);
        if (null === $record) {
            return false;
        }
        self::delete($id);
        Rollback_Audit::record('denied', $record);

        return true;
    }

    /**
     * Whether an authorization is good for this exact forced rollback now:
     * its record, or the refusal. Reads only, so a preview can ask it
     * (wordpress-mcp#1921); consume() asks it before using the approval up.
     *
     * @param array<string, mixed> $binding Rollback_Conflicts::binding() computed now.
     * @return array<string, mixed>|\WP_Error
     */
    public static function check(string $id, string $action, string $target, array $binding): array|\WP_Error
    {
        $record = '' === $id ? null : self::find($id);
        if (null === $record) {
            return self::refused('rollback_force_approval_missing', 'No forced-rollback authorization has this approval_id. Nothing was restored.');
        }
        if ('approved' !== $record['status']) {
            return self::refused('rollback_force_not_approved', 'This forced rollback has not been approved in wp-admin yet. Nothing was restored.');
        }
        if (self::int($record['expires']) < self::now()) {
            return self::refused('rollback_force_approval_expired', 'This forced-rollback authorization expired. Nothing was restored; request a new approval.');
        }
        $same = $record['action'] === $action
            && $record['target'] === $target
            && self::int($record['user_id']) === get_current_user_id()
            && $record['client_id'] === Bearer_Auth::current_client_id()
            && $record['site'] === self::site();
        if (! $same) {
            return self::refused('rollback_force_approval_mismatch', 'This authorization was approved for a different rollback, user, client or site. Nothing was restored.');
        }
        if (! hash_equals(self::canonical($record['binding']), self::canonical($binding))) {
            return self::refused('rollback_force_approval_mismatch', 'The objects changed again after this forced rollback was approved, so the approval no longer describes what would be overwritten. Nothing was restored; request a new approval.');
        }

        return $record;
    }

    /**
     * Check and consume an authorization for this exact forced rollback.
     * Called with the objects' locks held and the conflicts just rechecked.
     *
     * @param array<string, mixed> $binding Rollback_Conflicts::binding() computed now.
     */
    public static function consume(string $id, string $action, string $target, array $binding): bool|\WP_Error
    {
        $record = self::check($id, $action, $target, $binding);
        if ($record instanceof \WP_Error) {
            if ('rollback_force_approval_expired' === $record->get_error_code()) {
                self::delete($id);
            }
            return $record;
        }

        // Single use: the row goes only if it is still exactly the approved
        // one; a replay or a concurrent second use deletes nothing.
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic single-use consume of this plugin's own row.
        $deleted = $db->query((string) $db->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $db->options, self::PREFIX . $id, maybe_serialize($record)));
        wp_cache_delete(self::PREFIX . $id, 'options');
        if (1 !== $deleted) {
            return self::refused('rollback_force_approval_used', 'This forced-rollback authorization was already used. Nothing was restored.');
        }

        return true;
    }

    /**
     * Whether the current user may force without a per-call approval: the
     * wpmcp_force_rollback capability granted explicitly, never through
     * manage_options or super admin, and never on a read-only connection.
     */
    public static function may_force_unattended(): bool
    {
        if (self::read_only()) {
            return false;
        }
        $user = wp_get_current_user();

        return $user->exists() && true === ($user->allcaps[ self::CAPABILITY ] ?? false);
    }

    /** Whether the current connection is read-only (an MCP read scope). */
    public static function read_only(): bool
    {
        $current = Client_Access::current();

        return null !== $current && $current['read_only'];
    }

    /**
     * Pending and approved records, newest first, for the wp-admin notice.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own rows by prefix.
        $names = $db->get_col((string) $db->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $db->options, $db->esc_like(self::PREFIX) . '%'));
        $out   = [];
        foreach ($names as $name) {
            $record = is_string($name) ? self::find(substr($name, strlen(self::PREFIX))) : null;
            if (null === $record) {
                continue;
            }
            if (self::int($record['expires']) < self::now()) {
                self::delete(substr($name, strlen(self::PREFIX)));
                continue;
            }
            $out[] = $record;
        }
        usort($out, static fn (array $a, array $b): int => self::int($b['created']) <=> self::int($a['created']));

        return $out;
    }

    /**
     * A record read fresh from the database, or null when it is missing or
     * its HMAC does not verify (a tampered row is no approval).
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        if ('' === $id) {
            return null;
        }
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read past the options cache: approvals must never be stale.
        $raw = $db->get_var((string) $db->prepare('SELECT option_value FROM %i WHERE option_name = %s', $db->options, self::PREFIX . $id));
        if (! is_string($raw)) {
            return null;
        }
        $record = maybe_unserialize($raw);
        $mac    = is_array($record) ? ($record['mac'] ?? null) : null;
        if (! is_array($record) || ! is_string($mac)) {
            return null;
        }
        /** @var array<string, mixed> $record */
        if (! hash_equals(self::mac($record), $mac)) {
            return null;
        }

        return $record;
    }

    /**
     * approval_required() for a preview: the same code, and no request is
     * recorded (wordpress-mcp#1921).
     *
     * @param array<string, mixed> $binding
     */
    public static function approval_needed(array $binding, string $what): \WP_Error
    {
        return new \WP_Error(
            self::needed_code($binding),
            sprintf('%s with mode "force" needs a person to approve it in wp-admin. This preview recorded no request: repeat the call without preview to ask for one.', $what),
            [ 'status' => 409 ]
        );
    }

    /**
     * The code of a forced rollback that needs an approval: its own one when
     * undo points without a fingerprint are among what it restores.
     *
     * @param array<string, mixed> $binding
     */
    private static function needed_code(array $binding): string
    {
        if (! isset($binding['legacy']) || ! is_array($binding['legacy'])) {
            return 'rollback_force_approval_required';
        }
        $statuses = array_map(static fn (mixed $i): mixed => is_array($i) ? ($i['status'] ?? '') : '', $binding['legacy']);
        return in_array(Rollback_Conflicts::LEGACY, $statuses, true) ? Rollback_Conflicts::REFUSED_LEGACY : Rollback_Conflicts::REFUSED_MISSING;
    }

    /**
     * The refusal of a forced rollback with no usable authorization, after
     * recording a new pending request the person can approve.
     *
     * @param array<string, mixed> $binding
     */
    public static function approval_required(string $action, string $target, array $binding, string $what): \WP_Error
    {
        $record = self::request($action, $target, $binding);
        Rollback_Audit::record('requested', $record);
        $id     = is_string($record['id']) ? $record['id'] : '';

        // A restore of undo points without a fingerprint (legacy or
        // missing_fingerprint, Rollback_Conflicts): the same approval,
        // refused under its own code and saying why.
        if (isset($binding['legacy']) && is_array($binding['legacy'])) {
            $statuses = array_map(static fn (mixed $i): mixed => is_array($i) ? ($i['status'] ?? '') : '', $binding['legacy']);
            return new \WP_Error(
                self::needed_code($binding),
                sprintf(
                    '%s restores undo points without a conflict fingerprint (recorded by WPMCP 2.0.x, or by a write that did not complete the record): historical conflict detection is unavailable, so changes made since cannot be ruled out and a person must approve the restore. Nothing was restored. A request was recorded: ask a site manager to approve it under WPMCP in wp-admin, then repeat this call with mode "force" and approval_id "%s" within %d minutes of approval. If the objects change before then, the approval is refused.',
                    $what,
                    $id,
                    intdiv(self::APPROVED_TTL, 60)
                ),
                [ 'status' => 409, 'approval_id' => $record['id'], 'approve_in' => admin_url(), 'conflict_detection' => 'unavailable', 'historical_conflict_checked' => false, 'warning_codes' => Rollback_Conflicts::warning_codes($statuses) ]
            );
        }

        return new \WP_Error(
            self::needed_code($binding),
            sprintf(
                '%s would overwrite changes made since, so a forced rollback needs a person to approve it. Nothing was restored. A request was recorded: ask a site manager to approve it under WPMCP in wp-admin, then repeat this call with approval_id "%s" within %d minutes of approval.',
                $what,
                $id,
                intdiv(self::APPROVED_TTL, 60)
            ),
            [ 'status' => 409, 'approval_id' => $record['id'], 'approve_in' => admin_url() ]
        );
    }

    private static function refused(string $code, string $message): \WP_Error
    {
        return new \WP_Error($code, $message, [ 'status' => 409 ]);
    }

    /** @param array<string, mixed> $record */
    private static function mac(array $record): string
    {
        unset($record['mac']);

        return hash_hmac('sha256', self::canonical($record), wp_salt('auth'));
    }

    private static function canonical(mixed $value): string
    {
        if (is_array($value)) {
            ksort($value);
            $value = array_map(static fn (mixed $v): mixed => is_array($v) ? json_decode(self::canonical($v), true) : $v, $value);
        }

        return (string) wp_json_encode($value);
    }

    /**
     * Replace the stored record only if it is still $old.
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     */
    private static function swap(string $id, array $old, array $new): bool
    {
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap of this plugin's own row.
        $changed = $db->query((string) $db->prepare('UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $db->options, maybe_serialize($new), self::PREFIX . $id, maybe_serialize($old)));
        wp_cache_delete(self::PREFIX . $id, 'options');

        return 1 === $changed;
    }

    private static function delete(string $id): void
    {
        delete_option(self::PREFIX . $id);
    }

    private static function site(): string
    {
        return (string) get_current_blog_id() . '|' . home_url();
    }

    private static function now(): int
    {
        return self::$now ?? time();
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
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
