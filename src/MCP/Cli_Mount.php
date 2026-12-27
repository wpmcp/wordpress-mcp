<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether the running WP-CLI command can use the MCP server.
 *
 * Under WP-CLI the MCP Adapter starts on init, whatever the command, and
 * mounting the server registers every ability: about 32 MB on each
 * `wp option get` or `wp plugin list`. So the server is mounted only for the
 * commands that serve MCP and for those that run code of the user's own,
 * which may ask the adapter or the REST API for it. Every other command still
 * gets the abilities from the Abilities API the moment it asks for them, as a
 * front-end request or a cron run does.
 */
final class Cli_Mount
{
    private const COMMANDS = [ 'mcp-adapter', 'mcp-stdio', 'eval', 'eval-file', 'shell' ];

    /** Asked on mcp_adapter_init, which fires once per process. */
    public static function mounts(): bool
    {
        return self::serves(self::command());
    }

    /** An unknown command mounts the server, as every command did before. */
    public static function serves(?string $command): bool
    {
        return null === $command || in_array($command, self::COMMANDS, true);
    }

    /**
     * Builds the REST server before the first tool runs in a session that
     * serves MCP under WP-CLI, where no request has built it yet.
     *
     * Elementor reads a global colour or font through its own REST routes
     * while it writes a page's CSS. With no REST server yet, it first removes
     * every rest_api_init action, so the server it builds has no WordPress
     * routes, and every later REST call of the session finds none
     * (wpmcp-pro#1148). It leaves a server that exists as it is.
     */
    public static function keep_rest_routes(): void
    {
        rest_get_server();
    }

    /** The first word after `wp`, global flags and aliases aside, or null when WP-CLI does not say. */
    private static function command(): ?string
    {
        if (! class_exists('\WP_CLI') || ! is_callable([ '\WP_CLI', 'get_runner' ])) {
            return null;
        }
        $runner = \WP_CLI::get_runner();
        // @phpstan-ignore property.notFound (WP-CLI's runner hands out its private properties to read.)
        $words = is_object($runner) ? $runner->arguments : null;
        $word  = is_array($words) ? reset($words) : null;

        return is_string($word) && '' !== $word ? $word : null;
    }
}
