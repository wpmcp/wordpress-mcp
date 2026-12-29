<?php

namespace WPMCP\MCP;

use WPMCP\Connect\Client_Config_Generator;
use WPMCP\Kernel\Request_Context;
use WP\MCP\Core\McpAdapter;
use WP\MCP\Domain\Prompts\McpPrompt;
use WP\MCP\Domain\Resources\McpResource;
use WP\MCP\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface;
use WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler;
use WP\MCP\Transport\HttpTransport;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Mounts the MCP JSON-RPC transport this plugin has always advertised.
 *
 * wp_register_ability() makes a tool callable in-process and, with
 * show_in_rest, visible over WordPress's own abilities REST routes. Neither
 * of those is MCP. The protocol transport - initialize, tools/list,
 * tools/call, session handling - belongs to the WordPress MCP Adapter, and
 * the adapter only serves servers that are explicitly registered with it
 * during mcp_adapter_init. Nothing did that, so /wp-json/mcp/wpmcp-server
 * 404'd while README, the Connection screen and get-connection-info all
 * handed clients that exact URL.
 *
 * A custom server (rather than the adapter's default one) is what this
 * plugin's design already assumes everywhere else: the default server
 * exposes generic discover/execute meta-tools, whereas a custom server
 * publishes each ability as its own named tool, which is what
 * list-tool-catalog, the compact-mode tools/list filter and the handshake
 * instructions are all written against.
 */
class Server
{
    /** Must match Client_Config_Generator::ROUTE, asserted by the test suite. */
    public const SERVER_ID = 'wpmcp-server';
    public const REST_NAMESPACE = 'mcp';

    /**
     * The server_name the adapter reports as serverInfo.name on the
     * handshake. Distinct from SERVER_ID (which is the registry key and the
     * route), and shared with Stdio_Transport so the two transports do not
     * identify themselves differently to the same client.
     */
    public const SERVER_NAME = 'wpmcp';

    public static function register(): void
    {
        // Suppress the adapter's own default server. It publishes generic
        // discover-abilities / get-ability-info / execute-ability meta-tools
        // on a second endpoint, which would be a way to reach abilities
        // without passing this plugin's compact-mode tools/list filter or
        // its handshake instructions - an exposure surface we do not own and
        // did not ask for. Every wpmcp tool is published by our own server
        // below, gated exactly as the rest of the plugin expects.
        add_filter('mcp_adapter_create_default_server', '__return_false');

        // The adapter ships as a library, not a plugin, so nothing calls its
        // bootstrap for us. Instantiating the adapter is what schedules its
        // own init (and therefore mcp_adapter_init) on rest_api_init. Boot
        // immediately when plugins_loaded has already fired, otherwise the
        // hook would never run and the endpoint would silently not exist.
        if (did_action('plugins_loaded')) {
            self::boot();
        } else {
            add_action('plugins_loaded', [self::class, 'boot'], 20);
        }

        add_action('mcp_adapter_init', [self::class, 'create_server']);

        // One step before the adapter's own init, which runs at 15 on a REST
        // request and at 20 on init under WP-CLI.
        add_action('rest_api_init', [self::class, 'declare_adapter_version'], 14);
        if (defined('WP_CLI') && WP_CLI) {
            add_action('init', [self::class, 'declare_adapter_version'], 19);
        }

        // MCP 2026-07-28 on this route whichever adapter copy mounts it
        // (issue #386): server/discover always, the rest only when the
        // adapter predates the revision.
        Modern_Http_Bridge::register();

        // The session row's size limit, whichever adapter copy runs.
        Initialize_Size_Limit::register();

        // How long the server took, on every response of this route, so a
        // slow handshake through a tunnel can be split into server and
        // network time (issue #733).
        Handshake_Timing::register();
    }

    public static function boot(): void
    {
        if (! class_exists(McpAdapter::class)) {
            return;
        }
        // Route_Scoped_Mount::FLAG, read here so that while it is off (the
        // default) no request loads the scoping classes at all.
        if (! defined('WPMCP_ROUTE_SCOPED_MCP') || true !== (bool) constant('WPMCP_ROUTE_SCOPED_MCP')) {
            McpAdapter::instance();
            return;
        }
        $scope = new Route_Scoped_Mount(true);
        if ($scope->mounts(static fn (): Request_Context => Request_Context::from_globals())) {
            McpAdapter::instance();
        }
    }

    /**
     * Adapter 0.7.0 and later logs a deprecation notice when it starts
     * without WP_MCP_VERSION, and then defines the constant itself. Defining
     * it here gives the same value without the notice (wordpress-mcp#1955).
     * Not at boot: Elementor reads the constant on plugins_loaded to decide
     * whether to add its own MCP hooks. An older adapter copy that wins the
     * autoload may have no VERSION and needs nothing.
     */
    public static function declare_adapter_version(): void
    {
        $version = McpAdapter::class . '::VERSION';
        if (! defined('WP_MCP_VERSION') && class_exists(McpAdapter::class, false) && defined($version)) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the adapter's own constant.
            define('WP_MCP_VERSION', constant($version));
        }
    }

    /**
     * @param McpAdapter $adapter Passed by the adapter's own action.
     */
    public static function create_server($adapter): void
    {
        if (! is_object($adapter) || ! method_exists($adapter, 'create_server')) {
            return;
        }

        // Before tool_names(): reading the abilities registers all of them.
        if (defined('WP_CLI') && WP_CLI) {
            if (! Cli_Mount::mounts()) {
                return;
            }
            add_action('wp_before_execute_ability', [ Cli_Mount::class, 'keep_rest_routes' ]);
        }

        $tools = self::tool_names();
        if ([] === $tools) {
            // No abilities registered (every one governance-disabled, or the
            // master exposure switch is off). Mounting an empty server would
            // advertise a working endpoint with nothing behind it.
            return;
        }

        $result = $adapter->create_server(
            self::SERVER_ID,
            self::REST_NAMESPACE,
            self::SERVER_ID,
            self::SERVER_NAME,
            __('AI builds and edits your WordPress site, with a snapshot before each supported write.', 'wpmcp'),
            defined('WPMCP_VERSION') ? WPMCP_VERSION : '0.0.0',
            [ HttpTransport::class ],
            self::error_handler(),
            NullMcpObservabilityHandler::class,
            $tools,
            self::resources(),
            self::prompts()
        );

        if (is_wp_error($result)) {
            // Never fatal: a site whose MCP server failed to mount must still
            // serve its admin screens and its REST abilities routes.
            error_log('[wpmcp] MCP server registration failed: ' . $result->get_error_message()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Our handler keeps an unauthenticated probe's expected 401 out of the
     * error log unless debug is on (wpmcp/wpmcp-pro#260). It implements the
     * adapter's interface, so an older adapter copy that wins the autoload
     * without that interface gets the adapter's own handler instead of a
     * fatal on every REST request.
     *
     * @return class-string<McpErrorHandlerInterface>
     */
    private static function error_handler(): string
    {
        return interface_exists(McpErrorHandlerInterface::class)
            ? Mcp_Error_Log::class
            : ErrorLogMcpErrorHandler::class;
    }

    /**
     * The abilities to publish as MCP tools.
     *
     * Read from the live Abilities registry rather than from our own
     * Registrar, so an ability that was declared but gated away (pro tier
     * without a licence, governance-disabled, memory-blocked) is absent from
     * the MCP surface for the same reason it is absent everywhere else,
     * without this class re-implementing any of those decisions.
     *
     * @return string[]
     */
    private static function tool_names(): array
    {
        if (! function_exists('wp_get_abilities')) {
            return [];
        }

        $names = [];
        foreach (wp_get_abilities() as $key => $ability) {
            $name = is_object($ability) && method_exists($ability, 'get_name')
                ? $ability->get_name()
                : (string) $key;

            if (str_starts_with($name, 'wpmcp/')) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The skills library as MCP prompts (issue #301). Each one defers its
     * permission and its content to Context_Primitives, i.e. to the live
     * get-skill ability, so a prompt is governed exactly like the tool.
     *
     * @return McpPrompt[]
     */
    private static function prompts(): array
    {
        // An older adapter copy that wins the autoload (WooCommerce 11.2
        // bundles adapter 0.1.0) has the class but no fromArray(); without
        // this check every REST request fatals on rest_api_init (issue #500).
        if (! class_exists(McpPrompt::class) || ! method_exists(McpPrompt::class, 'fromArray')) {
            return [];
        }

        $prompts = [];
        foreach (Context_Primitives::prompts() as $descriptor) {
            $name   = $descriptor['name'];
            $prompt = McpPrompt::fromArray($descriptor + [
                'permission' => static fn () => Context_Primitives::prompt_permission($name),
                'handler'    => static fn () => Context_Primitives::render_prompt($name),
            ]);
            if (! is_wp_error($prompt)) {
                $prompts[] = $prompt;
            }
        }

        return $prompts;
    }

    /**
     * Read-only site context as MCP resources (issue #301), governed by the
     * backing tool the same way as the prompts above.
     *
     * @return McpResource[]
     */
    private static function resources(): array
    {
        // Same older adapter copies as prompts() above (issue #500).
        if (! class_exists(McpResource::class) || ! method_exists(McpResource::class, 'fromArray')) {
            return [];
        }

        $resources = [];
        foreach (Context_Primitives::resources() as $descriptor) {
            $uri      = $descriptor['uri'];
            $resource = McpResource::fromArray($descriptor + [
                'permission' => static fn () => Context_Primitives::resource_permission($uri),
                'handler'    => static fn () => Context_Primitives::read_resource($uri),
            ]);
            if (! is_wp_error($resource)) {
                $resources[] = $resource;
            }
        }

        return $resources;
    }

    /** The absolute endpoint, for anything that needs to show it to a user. */
    public static function endpoint(): string
    {
        return Client_Config_Generator::endpoint();
    }
}
