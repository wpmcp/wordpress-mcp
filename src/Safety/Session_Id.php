<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Auth\Bearer_Auth;
use WPMCP\MCP\Plan_Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The session a write records its undo point under (issue #1255).
 *
 * rollback-session undoes every undo point recorded under one session id, so
 * a write takes the caller's session_id from its input: one chat's writes then
 * roll back together and leave another chat's alone. A write given none
 * records under the connection's own session when it came over one
 * (connection(), wpmcp-pro#597), else under the shared 'default' session.
 *
 * While a plan runs (MCP\Plan_Context, issue #1134) the plan's own session
 * stands in for every one of these, so the tools that read a session for
 * their own bookkeeping agree with the ledger, where Snapshot_Store::save()
 * records the run's undo points under the plan's session.
 *
 * Outside a plan, given() and of() are pure: they read only the input they
 * are given.
 * @api pro
 */
final class Session_Id
{
    /**
     * The catch-all session of writes that name none.
     *
     * @api pro
     */
    public const SHARED = 'default';

    /**
     * The prefix of a connection's automatic session (connection()).
     *
     * @api pro
     */
    public const CONNECTION_PREFIX = 'conn-';

    /**
     * The session_id that names the caller's own session (wpmcp-pro#598).
     *
     * @api pro
     */
    public const CURRENT = 'current';

    /**
     * The caller's session_id, or null when none is given.
     *
     * @param array<mixed> $args The ability input.
     * @api pro
     */
    public static function given(array $args): ?string
    {
        if ('' !== Plan_Context::run()) {
            return Plan_Context::run();
        }
        $session = $args['session_id'] ?? null;
        return is_string($session) && '' !== $session ? $session : null;
    }

    /**
     * The session to record under: the caller's, else the shared one.
     *
     * @param array<mixed> $args The ability input.
     * @api pro
     */
    public static function of(array $args): string
    {
        return self::given($args) ?? self::SHARED;
    }

    /**
     * The automatic session of the connection this request came over, or
     * null when there is none (WP-CLI, wp-admin): conn- plus the first 16
     * hex of the sha256 of the transport's Mcp-Session-Id, or, without one,
     * of the OAuth client and user of the bearer token. A reconnect gets a
     * new Mcp-Session-Id and so starts a new group (wpmcp-pro#597).
     * @api pro
     */
    public static function connection(): ?string
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only hashed, never stored or printed.
        $transport = isset($_SERVER['HTTP_MCP_SESSION_ID']) && is_string($_SERVER['HTTP_MCP_SESSION_ID']) ? trim(wp_unslash($_SERVER['HTTP_MCP_SESSION_ID'])) : '';
        if ('' !== $transport) {
            return self::CONNECTION_PREFIX . substr(hash('sha256', $transport), 0, 16);
        }

        $token = Bearer_Auth::current_token();
        if (null !== $token) {
            return self::CONNECTION_PREFIX . substr(hash('sha256', $token['client_id'] . ':' . $token['user_id']), 0, 16);
        }

        return null;
    }

    /**
     * The session a write recorded under $session records under: the
     * connection's own in place of the shared one, when there is one.
     * @api pro
     */
    public static function record_under(string $session): string
    {
        if ('' !== Plan_Context::run()) {
            return Plan_Context::run();
        }
        return self::SHARED === $session ? (self::connection() ?? self::SHARED) : $session;
    }

    /**
     * The session a write that names none records under right now, which
     * session_id "current" stands for: the connection's own, else the
     * shared one (wpmcp-pro#598).
     * @api pro
     */
    public static function current(): string
    {
        return self::record_under(self::SHARED);
    }
}
