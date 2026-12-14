<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Admin\Management_Access;
use WPMCP\Auth\Bearer_Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Confirmation that comes from a person, never from an argument the model
 * writes (wpmcp-pro#369).
 *
 * Money and closing actions (an order moved to a paid or closed status, a
 * subscription's status, cancellation or earlier renewal, a refund) used to
 * run on confirm:true in the call's own arguments. The model writes those
 * arguments, so it could confirm for the user. Now confirm:true is never
 * proof for these gates. One of three things is:
 *
 * 1. The client asked the person (MCP elicitation) and the person
 *    accepted. The transport runs the confirmed call inside
 *    within(..., confirmed: true); nothing the model sends can set that.
 *    The Pro chat does the same after its own per-call approval in wp-admin.
 * 2. A person approved a recorded request in wp-admin (the fallback for a
 *    client that cannot ask), and the call carries that request's
 *    approval_id. The approval is bound to the gate, the exact arguments
 *    (confirm and approval_id aside), the user, the MCP client and the
 *    site; it is single-use and expires APPROVED_TTL seconds after approval.
 * 3. Nothing else. Without either, check() refuses: with
 *    confirmation_required when the transport can ask the person (it then
 *    asks, even when the call already carries confirm:true), otherwise
 *    with approval_required after recording a pending request.
 *
 * Records are options under PREFIX, carry an HMAC keyed with the site's
 * auth salt and are locked against the generic option tools (Option_Guard),
 * so an option write cannot mint an approval. Approval is a cookie-session
 * admin-post action with a nonce (Person_Approval_Notice); no MCP or REST
 * credential reaches it.
 * @api pro
 */
final class Person_Confirmation
{
    /** @api pro */
    public const PREFIX = 'wpmcp_person_approval_';

    /**
     * Refusal code when the transport can ask the person.
     *
     * @api pro
     */
    public const CODE_CONFIRM = 'confirmation_required';

    /**
     * Refusal code when a person must approve in wp-admin.
     *
     * @api pro
     */
    public const CODE_APPROVAL = 'approval_required';

    /**
     * Data flag every refusal from this gate carries.
     *
     * @api pro
     */
    public const DATA_FLAG = 'person_confirmation';

    /**
     * Seconds a pending request waits for a person.
     *
     * @api pro
     */
    public const PENDING_TTL = 3600;

    /**
     * Seconds an approved request stays usable.
     *
     * @api pro
     */
    public const APPROVED_TTL = 600;

    /** Arguments that never change what an approval is for. */
    private const UNBOUND_ARGS = [ 'confirm', 'approval_id' ];

    private static bool $can_elicit = false;

    private static bool $confirmed = false;

    /** Clock override for tests. */
    private static ?int $now = null;

    /** @api pro */
    public static function set_clock_for_tests(?int $timestamp): void
    {
        self::$now = $timestamp;
    }

    /**
     * Run $call with the transport's channel to the person: $can_elicit
     * when it can ask through the client, $confirmed when the person
     * already accepted this exact call. Both are restored afterwards, also
     * on a throw.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     * @api pro
     */
    public static function within(bool $can_elicit, bool $confirmed, callable $call): mixed
    {
        $was_elicit    = self::$can_elicit;
        $was_confirmed = self::$confirmed;
        self::$can_elicit = $can_elicit;
        self::$confirmed  = $confirmed;
        try {
            return $call();
        } finally {
            self::$can_elicit = $was_elicit;
            self::$confirmed  = $was_confirmed;
        }
    }

    /**
     * Whether a person confirmed the call now running (elicitation or chat approval).
     *
     * @api pro
     */
    public static function confirmed(): bool
    {
        return self::$confirmed;
    }

    /**
     * The gate. Null when a person confirmed this call (the running call was
     * confirmed, or approval_id names an approved request for exactly this
     * call, which is consumed); otherwise the refusal.
     *
     * @param array<string, mixed> $args The tool's own arguments.
     * @param string               $what What the action does, for the person.
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     * @api pro
     */
    public static function check(string $gate, array $args, string $what): ?array
    {
        if (self::$confirmed) {
            return null;
        }
        if ('' !== self::approval_id($args)) {
            $used = self::consume($gate, $args);
            return true === $used ? null : $used;
        }

        return self::refusal($gate, $args, $what);
    }

    /**
     * Whether approval_id names an approved, unexpired request for exactly
     * this call, without using it up. True, or the refusal.
     *
     * @param array<string, mixed> $args
     * @return true|array{code: string, message: string, data: array<string, mixed>}
     * @api pro
     */
    public static function approval_valid(string $gate, array $args): bool|array
    {
        $record = self::usable_record($gate, $args);

        return isset($record['record']) ? true : $record;
    }

    /**
     * Use up the approval approval_id names, if it is for exactly this
     * call. True, or the refusal.
     *
     * @param array<string, mixed> $args
     * @return true|array{code: string, message: string, data: array<string, mixed>}
     * @api pro
     */
    public static function consume(string $gate, array $args): bool|array
    {
        $found = self::usable_record($gate, $args);
        if (! isset($found['record'])) {
            return $found;
        }
        $record = $found['record'];

        // Single use: the row goes only if it is still exactly the approved
        // one; a replay or a concurrent second use deletes nothing.
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic single-use consume of this plugin's own row.
        $deleted = $db->query((string) $db->prepare('DELETE FROM %i WHERE option_name = %s AND option_value = %s', $db->options, self::PREFIX . self::approval_id($args), maybe_serialize($record)));
        wp_cache_delete(self::PREFIX . self::approval_id($args), 'options');
        if (1 !== $deleted) {
            return self::error('approval_used', 'This approval was already used. Nothing was changed; repeat the call without approval_id to ask again.');
        }

        return true;
    }

    /**
     * The refusal for a call no person has confirmed: ask through the
     * client when the transport can, else record a request for wp-admin.
     *
     * @param array<string, mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}
     * @api pro
     */
    public static function refusal(string $gate, array $args, string $what): array
    {
        $what = trim($what);
        if (self::$can_elicit) {
            return [
                'code'    => self::CODE_CONFIRM,
                'message' => $what . ' The user must confirm this through the client; nothing was changed.',
                'data'    => [ self::DATA_FLAG => true ],
            ];
        }

        $record = self::request($gate, $args, $what);

        return [
            'code'    => self::CODE_APPROVAL,
            'message' => sprintf(
                '%1$s This needs the user\'s own approval, and this client cannot ask them, so nothing was changed. confirm:true from the AI does not count. A request was recorded: ask the user to approve it in wp-admin (%2$s, the WPMCP approval notice), then repeat this exact call with approval_id "%3$s" within %4$d minutes of approval.',
                $what,
                admin_url(),
                is_string($record['id']) ? $record['id'] : '',
                intdiv(self::APPROVED_TTL, 60)
            ),
            'data'    => [
                self::DATA_FLAG => true,
                'approval_id'   => $record['id'],
                'approve_in'    => admin_url(),
            ],
        ];
    }

    /**
     * Approve a pending request as $approver: the user who asked, or a
     * WPMCP site manager. Called only from the wp-admin handler.
     * @api pro
     */
    public static function approve(string $id, int $approver): bool|\WP_Error
    {
        $record = self::find($id);
        if (null === $record || 'pending' !== $record['status']) {
            return new \WP_Error('approval_missing', 'No pending request has this id.', [ 'status' => 404 ]);
        }
        if (! self::may_decide($record, $approver)) {
            return new \WP_Error('approval_forbidden', 'Only the user who asked or a WPMCP site manager can approve this.', [ 'status' => 403 ]);
        }
        if (self::int($record['expires']) < self::now()) {
            self::delete($id);
            return new \WP_Error('approval_expired', 'This request expired before it was approved. The AI must ask again.', [ 'status' => 410 ]);
        }
        $old                   = $record;
        $record['status']      = 'approved';
        $record['approved_by'] = $approver;
        $record['approved_at'] = self::now();
        $record['expires']     = self::now() + self::APPROVED_TTL;
        $record['mac']         = self::mac($record);
        if (! self::swap($id, $old, $record)) {
            return new \WP_Error('approval_missing', 'This request changed while it was being approved. Reload and try again.', [ 'status' => 409 ]);
        }

        return true;
    }

    /**
     * Drop a request (the user who asked, or a site manager, declined it).
     *
     * @api pro
     */
    public static function deny(string $id, int $approver): bool
    {
        $record = self::find($id);
        if (null === $record || ! self::may_decide($record, $approver)) {
            return false;
        }
        self::delete($id);

        return true;
    }

    /**
     * Pending requests $user may decide, newest first, for the wp-admin
     * notice. Expired ones are dropped on the way.
     *
     * @return array<int, array<string, mixed>>
     * @api pro
     */
    public static function pending_for(int $user): array
    {
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- lists this plugin's own rows by prefix.
        $names = $db->get_col((string) $db->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $db->options, $db->esc_like(self::PREFIX) . '%'));
        $out   = [];
        foreach ($names as $name) {
            $id     = is_string($name) ? substr($name, strlen(self::PREFIX)) : '';
            $record = self::find($id);
            if (null === $record) {
                continue;
            }
            if (self::int($record['expires']) < self::now()) {
                self::delete($id);
                continue;
            }
            if ('pending' === $record['status'] && self::may_decide($record, $user)) {
                $out[] = $record;
            }
        }
        usort($out, static fn (array $a, array $b): int => self::int($b['created']) <=> self::int($a['created']));

        return $out;
    }

    /**
     * A record read fresh from the database, or null when it is missing or
     * its HMAC does not verify (a tampered row is no approval).
     *
     * @return array<string, mixed>|null
     * @api pro
     */
    public static function find(string $id): ?array
    {
        if ('' === $id || 1 !== preg_match('/^[a-f0-9-]{36}$/', $id)) {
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
     * Record a pending request for this exact call.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function request(string $gate, array $args, string $what): array
    {
        $record = [
            'id'        => wp_generate_uuid4(),
            'gate'      => $gate,
            'args_hash' => self::args_hash($args),
            'what'      => $what,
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
     * The approved record approval_id names when it is for exactly this
     * call, as ['record' => ...], or the refusal. Fails closed: a missing,
     * tampered, pending, expired or mismatched record is no approval.
     *
     * @param array<string, mixed> $args
     * @return array{record: array<string, mixed>}|array{code: string, message: string, data: array<string, mixed>}
     */
    private static function usable_record(string $gate, array $args): array
    {
        $id     = self::approval_id($args);
        $record = self::find($id);
        if (null === $record) {
            return self::error('approval_missing', 'No approval has this approval_id. Nothing was changed; repeat the call without approval_id to ask again.');
        }
        if ('approved' !== $record['status']) {
            return self::error('approval_pending', 'This request has not been approved in wp-admin yet. Nothing was changed; ask the user to approve it, then repeat the call.');
        }
        if (self::int($record['expires']) < self::now()) {
            self::delete($id);
            return self::error('approval_expired', 'This approval expired. Nothing was changed; repeat the call without approval_id to ask again.');
        }
        $same = $gate === $record['gate']
            && is_string($record['args_hash']) && hash_equals($record['args_hash'], self::args_hash($args))
            && self::int($record['user_id']) === get_current_user_id()
            && $record['client_id'] === Bearer_Auth::current_client_id()
            && $record['site'] === self::site();
        if (! $same) {
            return self::error('approval_mismatch', 'This approval was given for a different action, arguments, user, client or site. Nothing was changed.');
        }

        return [ 'record' => $record ];
    }

    /** @param array<string, mixed> $record */
    private static function may_decide(array $record, int $user): bool
    {
        return $user > 0 && ($user === self::int($record['user_id']) || user_can($user, Management_Access::CAPABILITY));
    }

    /** @param array<string, mixed> $args */
    private static function approval_id(array $args): string
    {
        return is_string($args['approval_id'] ?? null) ? $args['approval_id'] : '';
    }

    /** @param array<string, mixed> $args */
    private static function args_hash(array $args): string
    {
        foreach (self::UNBOUND_ARGS as $key) {
            unset($args[ $key ]);
        }

        return hash('sha256', self::canonical($args));
    }

    /**
     * @param array<string, mixed> $data
     * @return array{code: string, message: string, data: array<string, mixed>}
     */
    private static function error(string $code, string $message, array $data = []): array
    {
        return [ 'code' => $code, 'message' => $message, 'data' => [ self::DATA_FLAG => true ] + $data ];
    }

    /** @param array<string, mixed> $record */
    private static function mac(array $record): string
    {
        unset($record['mac']);

        return hash_hmac('sha256', self::canonical($record), wp_salt('auth') . '|wpmcp-person-approval');
    }

    private static function canonical(mixed $value): string
    {
        return (string) wp_json_encode(self::sorted($value));
    }

    private static function sorted(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map([ self::class, 'sorted' ], $value);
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
