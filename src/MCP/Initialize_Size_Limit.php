<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Limits the initialize params to 4 KiB on the WPMCP route (issue #1955).
 *
 * The MCP Adapter keeps them in the user's session row. Its newer versions
 * have this limit, but the copy that runs can be an older one that another
 * plugin brings (see src/adapter-guard.php), so the route applies the same
 * rule itself: client icons are not counted and not kept, and params that
 * are still too large are refused as Invalid params.
 */
final class Initialize_Size_Limit
{
    /** The adapter's own limit on the serialized params; a real client sends a few hundred bytes. */
    private const MAX_BYTES = 4096;

    public static function register(): void
    {
        // Before Modern_Http_Bridge at 10; the permission check has passed.
        add_filter('rest_dispatch_request', [ self::class, 'check' ], 9, 3);
    }

    /**
     * @param mixed $result  Null unless an earlier callback already answered.
     * @param mixed $request The WP_REST_Request being dispatched.
     * @param mixed $route   The matched route.
     * @return mixed A refusal as WP_REST_Response, else $result.
     */
    public static function check(mixed $result, mixed $request, mixed $route = ''): mixed
    {
        if (
            null !== $result
            || ! $request instanceof \WP_REST_Request
            || '/' . Server::REST_NAMESPACE . '/' . Server::SERVER_ID !== $route
            || 'POST' !== $request->get_method()
        ) {
            return $result;
        }

        $message = json_decode($request->get_body(), true);
        $params  = is_array($message) && 'initialize' === ($message['method'] ?? null) ? ($message['params'] ?? null) : null;
        if (! is_array($message) || ! is_array($params) || self::fits($params)) {
            return $result;
        }

        if (is_array($params['clientInfo'] ?? null)) {
            unset($params['clientInfo']['icons']);
        }
        if (self::fits($params)) {
            self::drop_icons($request);
            return $result;
        }

        return new \WP_REST_Response([
            'jsonrpc' => '2.0',
            'id'      => $message['id'] ?? null,
            'error'   => [
                'code'    => -32602,
                'message' => sprintf('Invalid params: the initialize params are larger than %d bytes.', self::MAX_BYTES),
            ],
        ]);
    }

    /** @param array<array-key, mixed> $params */
    private static function fits(array $params): bool
    {
        return strlen(maybe_serialize($params)) <= self::MAX_BYTES;
    }

    /** Decoded as objects, so an empty object in the body stays one. */
    private static function drop_icons(\WP_REST_Request $request): void
    {
        $message = json_decode($request->get_body());
        if (! $message instanceof \stdClass || ! ($message->params ?? null) instanceof \stdClass || ! ($message->params->clientInfo ?? null) instanceof \stdClass) {
            return;
        }
        unset($message->params->clientInfo->icons);
        $request->set_body((string) wp_json_encode($message));
    }
}
