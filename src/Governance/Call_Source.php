<?php

namespace WPMCP\Governance;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Which door the current ability call came in by (issue #412), recorded as
 * the `source` of every governance audit row:
 *
 *  - mcp:    wpmcp's own endpoint (the HTTP route, the stdio transport, or
 *            another wpmcp REST route such as the in-admin chat);
 *  - rest:   core's abilities REST routes (/wp-abilities/v1/...);
 *  - server: any other REST route, e.g. another MCP server on the site;
 *  - cli:    WP-CLI outside the stdio transport;
 *  - php:    anything else, i.e. in-process PHP from another plugin, cron
 *            or an admin screen.
 *
 * A stack rather than a flag, keyed on the INNERMOST entry: a wpmcp tool
 * that dispatches a REST request to core's run route (call-rest) reports
 * that request as rest, so the site-wide layer still sees it.
 * @api pro
 */
class Call_Source
{
    /** @api pro */
    public const MCP    = 'mcp';
    /** @api pro */
    public const REST   = 'rest';
    /** @api pro */
    public const SERVER = 'server';
    /** @api pro */
    public const CLI    = 'cli';
    /** @api pro */
    public const PHP    = 'php';

    /** @var string[] */
    private static array $stack = [];

    /** @api pro */
    public static function register(): void
    {
        add_filter('rest_request_before_callbacks', [self::class, 'enter_rest'], PHP_INT_MIN, 3);
        add_filter('rest_request_after_callbacks', [self::class, 'leave_rest'], PHP_INT_MAX, 3);
    }

    /**
     * rest_request_before_callbacks: push the route's source. Core fires the
     * after filter for every before filter, so the stack stays balanced.
     *
     * @param mixed $response Passed through untouched.
     * @param mixed $handler  Unused.
     * @param mixed $request  The WP_REST_Request being served.
     * @return mixed
     * @api pro
     */
    public static function enter_rest($response, $handler = null, $request = null)
    {
        unset($handler);
        $route = $request instanceof \WP_REST_Request ? (string) $request->get_route() : '';
        self::enter(self::classify_route($route));

        return $response;
    }

    /**
     * @param mixed $response Passed through untouched.
     * @return mixed
     * @api pro
     */
    public static function leave_rest($response)
    {
        self::leave();

        return $response;
    }

    /**
     * Enter a source for the duration of a call; pair with leave().
     *
     * @api pro
     */
    public static function enter(string $source): void
    {
        self::$stack[] = $source;
    }

    /** @api pro */
    public static function leave(): void
    {
        array_pop(self::$stack);
    }

    /**
     * Run $fn, then put the stack back to the depth it had before, also when
     * $fn throws. Every in-process rest_do_request() goes through this: a
     * route callback that throws skips rest_request_after_callbacks, so the
     * source enter_rest() pushed would otherwise stay on the stack for the
     * rest of the PHP request and misclassify every later call (2.3.0
     * release gate, wordpress-mcp#1853).
     *
     * @api pro
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function guard(callable $fn)
    {
        $depth = count(self::$stack);
        try {
            return $fn();
        } finally {
            if (count(self::$stack) > $depth) {
                self::$stack = array_slice(self::$stack, 0, $depth);
            }
        }
    }

    /** @api pro */
    public static function current(): string
    {
        if ([] !== self::$stack) {
            return (string) end(self::$stack);
        }

        return defined('WP_CLI') && WP_CLI ? self::CLI : self::PHP;
    }

    /** @api pro */
    public static function classify_route(string $route): string
    {
        $route = '/' . ltrim(strtolower($route), '/');

        if (str_starts_with($route, '/mcp/wpmcp-server') || str_starts_with($route, '/wpmcp/')) {
            return self::MCP;
        }
        if (str_starts_with($route, '/wp-abilities/')) {
            return self::REST;
        }

        return self::SERVER;
    }
}
