<?php

declare(strict_types=1);

namespace WPMCP\MCP;

use WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The MCP adapter's error handler for the wpmcp server (wpmcp/wpmcp-pro#260).
 *
 * Writes the same line the adapter's ErrorLogMcpErrorHandler writes, with one
 * exception: an unauthenticated request. Every OAuth client opens with an
 * unauthenticated probe to get the 401 and its resource_metadata, and so does
 * every scanner that finds the route, so the adapter's "Permission denied for
 * MCP API access. User ID 0" line is an expected, correct 401 rather than an
 * error. It is written only with debug on (WP_DEBUG, or the
 * wpmcp_mcp_log_denied_access filter), and as a notice. Every other message,
 * including a denial for a signed-in user, is logged exactly as before.
 *
 * The adapter instantiates this by class name with no arguments, so it reads
 * WordPress directly instead of taking constructor dependencies.
 */
final class Mcp_Error_Log implements McpErrorHandlerInterface
{
    private const DENIED_PREFIX  = 'Permission denied for MCP API access';
    private const DENIED_CONTEXT = 'HttpTransport::check_permission';

    /**
     * @param array<mixed> $context
     */
    public function log(string $message, array $context = [], string $type = 'error'): void
    {
        $user_id = function_exists('get_current_user_id') ? get_current_user_id() : 0;

        if (0 === $user_id && self::is_denied_access($message, $context)) {
            if (! self::denied_access_is_logged()) {
                return;
            }
            $type = 'notice';
        }

        error_log(sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            '[%s] %s | Context: %s | User ID: %d',
            strtoupper($type),
            $message,
            (string) wp_json_encode($context),
            $user_id
        ));
    }

    /**
     * Whether an unauthenticated request to the MCP route is logged at all.
     * Off unless WP_DEBUG is on; the filter lets an owner who wants every
     * anonymous attempt on record turn it on without debug mode.
     */
    public static function denied_access_is_logged(): bool
    {
        $debug = defined('WP_DEBUG') && WP_DEBUG;

        return true === (bool) apply_filters('wpmcp_mcp_log_denied_access', $debug);
    }

    /**
     * @param array<mixed> $context
     */
    private static function is_denied_access(string $message, array $context): bool
    {
        return str_starts_with($message, self::DENIED_PREFIX)
            && in_array(self::DENIED_CONTEXT, $context, true);
    }
}
