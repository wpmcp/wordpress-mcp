<?php

namespace WPMCP\Auth;

use WPMCP\MCP\Transport_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Registers every OAuth 2.1 + Dynamic Client Registration endpoint (issue
 * #43), but ONLY when OAuth_Config::is_enabled() is true (default false).
 * When disabled, none of these endpoints serve OAuth: register() adds only
 * the authorization address, answering with a page that says OAuth is off
 * and how to switch it on (issues #581, #720), and no registration, token
 * or discovery endpoint exists.
 *
 * Two delivery mechanisms, because register_rest_route() refuses an empty
 * namespace (WordPress requires every REST route be namespaced, logging an
 * "incorrect usage" notice otherwise) and RFC 8414/9728 mandate the metadata
 * documents live at true top-level /.well-known/ paths, not under
 * /wp-json/{namespace}/:
 *
 *  - GET  /.well-known/oauth-authorization-server   (RFC 8414) via parse_request
 *  - GET  /.well-known/openid-configuration          (OpenID Connect Discovery
 *    form of the same metadata) via parse_request
 *  - GET  /.well-known/oauth-protected-resource      (RFC 9728) via parse_request,
 *    also at its path-suffixed form for the MCP endpoint
 *    (/.well-known/oauth-protected-resource/wp-json/mcp/wpmcp-server)
 *
 * All of these are relative to the site's home, so they reach WordPress on
 * every install shape. On a site whose home has a path (a subdirectory
 * install or a subdirectory multisite subsite) the issuer has that path
 * too, and the MCP authorization spec has clients try, in order:
 * /.well-known/oauth-authorization-server/<path> and
 * /.well-known/openid-configuration/<path> at the domain root, then
 * <path>/.well-known/openid-configuration. The last one is served here on
 * every install; the root forms are answered by the main site of a
 * multisite network for its subsites (Network_Sites, issue #473), and on a
 * single site in a subdirectory they are outside WordPress, so discovery
 * relies on the path-appended form.
 *
 * The well-known handler is attached at plugin load (register_well_known()),
 * not on rest_api_init: that action only fires when something builds the
 * REST server, which a plain GET for /.well-known/... never does.
 *  - POST /wp-json/wpmcp/v1/oauth/register            (RFC 7591 DCR) via register_rest_route
 *  - GET|POST /wp-json/wpmcp/v1/oauth/authorize         (sends the browser to the
 *    consent screen, which issues the authorization_code with PKCE; a
 *    client_id that is an https URL is a Client ID Metadata Document, #388)
 *  - POST /wp-json/wpmcp/v1/oauth/token                  (authorization_code exchange)
 *
 * permission_callback is '__return_true' on every REST route: each handler
 * does its own request-shaped authorization (DCR is open registration by
 * design, per RFC 7591; authorize only redirects to the consent screen,
 * which requires a signed-in WP user and a nonce-checked decision; token exchange is validated entirely by the
 * presented code/verifier, checked inside Token_Grant).
 *
 * A GET or POST to the authorization endpoint is a browser sent by a
 * client: it is redirected to the consent screen (OAuth_Consent_Page, issue #454), where
 * the signed-in user allows or denies the client and picks its access
 * level. Scopes (`mcp`, `mcp:read`) are enforced by Client_Access.
 *
 * See .superpowers/sdd/issue-43-report.md for the original architecture
 * writeup. Refresh tokens (#133), the consent screen and scope enforcement
 * (#454) came later, then RFC 7009 revocation at
 * POST /wp-json/wpmcp/v1/oauth/revoke and the OpenID jwks_uri at
 * GET /wp-json/wpmcp/v1/oauth/jwks (wpmcp-pro#230).
 */
class Endpoints
{
    public const REST_NAMESPACE = 'wpmcp/v1';

    private const MAX_REGISTRATION_BODY_BYTES = 16384;

    public function register(): void
    {
        if (! OAuth_Config::is_enabled()) {
            // One exception to "nothing exists while OAuth is off" (issues
            // #581 and #720): a client that remembered this site's
            // authorization address still opens it in the browser, and a
            // bare rest_no_route page left the person with no next step.
            // The address now says OAuth is off and how to switch it on.
            // It serves no OAuth at all: no client registration, no code,
            // no token, and the discovery documents stay absent.
            register_rest_route(self::REST_NAMESPACE, '/oauth/authorize', [
                'methods'             => [ 'GET', 'POST' ],
                'permission_callback' => '__return_true',
                'callback'            => [$this, 'oauth_off'],
            ]);
            return;
        }

        add_filter('rest_pre_dispatch', [self::class, 'limit_registration_body'], 1, 3);

        register_rest_route(self::REST_NAMESPACE, '/oauth/register', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [$this, 'register_client'],
        ]);

        // GET and POST both send the browser on to the consent screen, the
        // one place an authorization code is issued, after the signed-in
        // user's nonce-checked Allow (OAuth_Consent_Page::decide()). The
        // route itself issues nothing, so it is open to any caller.
        register_rest_route(self::REST_NAMESPACE, '/oauth/authorize', [
            'methods'             => [ 'GET', 'POST' ],
            'permission_callback' => '__return_true',
            'callback'            => [$this, 'authorize_redirect'],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/oauth/token', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [$this, 'token'],
        ]);

        // RFC 7009 revocation (wpmcp-pro#230): the client authenticates in
        // the handler, as at the token endpoint.
        register_rest_route(self::REST_NAMESPACE, '/oauth/revoke', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [$this, 'revoke'],
        ]);

        // The jwks_uri of the OpenID discovery document: an empty key set,
        // since no ID token is ever signed (wpmcp-pro#230).
        register_rest_route(self::REST_NAMESPACE, '/oauth/jwks', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => static fn (): \WP_REST_Response => new \WP_REST_Response(['keys' => []], 200),
        ]);
    }

    /** Test seam: when true, maybe_serve_well_known() returns its payload instead of echoing + exiting. */
    private static bool $test_mode = false;

    public static function set_test_mode(bool $enabled): void
    {
        self::$test_mode = $enabled;
    }

    /**
     * Attach the well-known handler. Called at plugin load on every install:
     * the handler itself answers nothing while OAuth is off, for this site
     * or for the network site a path-insertion URL names.
     */
    public static function register_well_known(): void
    {
        add_action('parse_request', [self::class, 'maybe_serve_well_known'], 1);
    }

    /**
     * Serve the OAuth discovery document the current request asks for:
     * this site's own, at a path relative to its home, or (on a multisite
     * main site) another network site's, at a path-insertion URL.
     *
     * @return array|null The payload when self::$test_mode is enabled (so
     *                     tests can assert on it without exit() tearing down
     *                     the process); null (after echoing + exit()) in
     *                     production, and null when the path names no
     *                     document this site can answer.
     */
    public static function maybe_serve_well_known(): ?array
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $raw = '' === $uri ? '' : untrailingslashit((string) wp_parse_url($uri, PHP_URL_PATH));
        if (! str_contains($raw, '/.well-known/')) {
            return null;
        }

        $local = self::site_relative_path($raw);
        if (null !== $local && OAuth_Config::is_enabled()) {
            $payload = self::document_for($local);
            if (null !== $payload) {
                return self::respond($payload);
            }
        }

        $payload = self::network_document_for($raw);

        return null === $payload ? null : self::respond($payload);
    }

    /** This site's own discovery document at $path (relative to its home), or null. */
    private static function document_for(string $path): ?array
    {
        if ('/.well-known/oauth-authorization-server' === $path) {
            return Authorization_Server_Metadata::build(self::issuer());
        }
        if ('/.well-known/openid-configuration' === $path) {
            return Authorization_Server_Metadata::build_openid(self::issuer());
        }
        if (Mcp_Resource::WELL_KNOWN_PATH === $path || Mcp_Resource::WELL_KNOWN_PATH . Mcp_Resource::relative_path() === $path) {
            return Protected_Resource_Metadata::build(Mcp_Resource::canonical(), self::issuer());
        }

        return null;
    }

    /**
     * Another network site's document at a path-insertion URL: the
     * well-known segment at the domain root, followed by that site's path
     * (and, for protected resource metadata, its MCP endpoint path).
     */
    private static function network_document_for(string $path): ?array
    {
        $host     = Network_Sites::current_host();
        $as_forms = [
            '/.well-known/oauth-authorization-server' => 'build',
            '/.well-known/openid-configuration'       => 'build_openid',
        ];
        foreach ($as_forms as $prefix => $builder) {
            if (str_starts_with($path, $prefix . '/')) {
                $site_path = substr($path, strlen($prefix));
                return Network_Sites::run_as($host, $site_path, static function () use ($builder, $host, $site_path): ?array {
                    if (! OAuth_Config::is_enabled() || ! self::home_is($host, $site_path)) {
                        return null;
                    }
                    return Authorization_Server_Metadata::$builder(self::issuer());
                });
            }
        }

        $prefix = Mcp_Resource::WELL_KNOWN_PATH . '/';
        $suffix = Mcp_Resource::relative_path();
        if (str_starts_with($path, $prefix) && str_ends_with($path, $suffix)) {
            $site_path = substr($path, strlen(Mcp_Resource::WELL_KNOWN_PATH), -strlen($suffix));
            if ('' === trim($site_path, '/')) {
                return null;
            }
            return Network_Sites::run_as($host, $site_path, static function () use ($host, $site_path, $suffix): ?array {
                if (! OAuth_Config::is_enabled() || ! self::home_is($host, $site_path) || Mcp_Resource::relative_path() !== $suffix) {
                    return null;
                }
                return Protected_Resource_Metadata::build(Mcp_Resource::canonical(), self::issuer());
            });
        }

        return null;
    }

    /**
     * Whether the current site's home is exactly $host + $path, so the
     * issuer a path-insertion URL on $host was built from is this site's.
     * A site whose home moved to another host (domain mapping) has an
     * issuer the requesting host does not own, and is never answered for.
     */
    private static function home_is(string $host, string $path): bool
    {
        // Host and port, as multisite stores the domain (wpmcp-pro#711).
        return Network_Sites::host_of(home_url()) === strtolower($host)
            && '/' . trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/') === '/' . trim($path, '/');
    }

    /**
     * rest_pre_dispatch: WordPress parses a JSON body during parameter
     * validation (has_valid_params), before the route callback runs, so the
     * 16 KB cap on POST /oauth/register is enforced here, ahead of that
     * decode (wpmcp-pro#520). An earlier result is kept; other routes and
     * methods pass through untouched.
     *
     * @param mixed $result  Existing dispatch result.
     * @param mixed $server  The REST server (unused).
     * @param mixed $request The request being dispatched.
     */
    public static function limit_registration_body(mixed $result, mixed $server, mixed $request): mixed
    {
        unset($server);
        if (null !== $result || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method()) {
            return $result;
        }
        if (0 !== strcasecmp('/' . self::REST_NAMESPACE . '/oauth/register', $request->get_route()) || ! OAuth_Config::is_enabled()) {
            return $result;
        }

        return self::registration_size_error($request);
    }

    private static function registration_size_error(\WP_REST_Request $request): ?\WP_REST_Response
    {
        if (strlen($request->get_body()) <= self::MAX_REGISTRATION_BODY_BYTES) {
            return null;
        }

        return self::error_response(new \WP_Error('invalid_client_metadata', 'The registration request body must be at most 16 KB.'), 400);
    }

    /**
     * $path relative to the site's home: the home's own path (a subdirectory
     * install or subsite) stripped, or null when $path lies outside it.
     */
    private static function site_relative_path(string $path): ?string
    {
        $base = rtrim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ('' === $base) {
            return $path;
        }
        if (! str_starts_with($path, $base . '/')) {
            return null;
        }

        return substr($path, strlen($base));
    }

    private static function respond(array $payload): ?array
    {
        if (self::$test_mode) {
            return $payload;
        }

        // The well-known documents are served outside the REST stack (see
        // the class docblock), so Transport_Guard's rest_pre_serve hook
        // never sees them. They still must not be cached: a proxy holding
        // an old authorization-server document after a domain change points
        // every new client at endpoints that no longer exist (issue #133).
        Transport_Guard::send_no_store_headers();
        header('Content-Type: application/json');
        echo wp_json_encode($payload);
        exit;
    }

    public function register_client(\WP_REST_Request $request): \WP_REST_Response
    {
        // Over REST the cap already ran in limit_registration_body(), before
        // WordPress decoded the body; kept here for direct callers.
        $error = self::registration_size_error($request);
        if (null !== $error) {
            return $error;
        }

        $result = Client_Registration::register($request->get_params(), self::client_key());

        if (is_wp_error($result)) {
            return self::error_response($result, 400);
        }

        return new \WP_REST_Response($result, 201);
    }

    /**
     * A browser arriving at the authorization endpoint (RFC 6749 4.1.1) is
     * sent on to the consent screen in wp-admin, which handles signing in
     * and asks the user. Nothing is validated or issued here; the consent
     * screen vets the request before it shows or redirects anywhere, and is
     * the only place a code is issued.
     *
     * RFC 6749 lets a client use POST here as well; the parameters then come
     * in the form body, and the answer is a 303 so the browser follows it
     * with a GET to the consent screen.
     */
    public function authorize_redirect(\WP_REST_Request $request): \WP_REST_Response
    {
        $params = $request->get_query_params();
        $status = 302;
        if ('POST' === $request->get_method()) {
            $params = $request->get_body_params() + $params;
            $status = 303;
        }

        $response = new \WP_REST_Response(null, $status);
        $response->header('Location', \WPMCP\Admin\OAuth_Consent_Page::url($params));

        return $response;
    }

    /**
     * The authorization address while OAuth is off (issues #581, #720): a
     * 404, since there is no sign-in service here, that says why and how to
     * switch it on, in the Connection screen's words. A browser gets it as
     * a small HTML page; a client asking for JSON gets an OAuth-style error
     * body with the same text.
     */
    public function oauth_off(\WP_REST_Request $request): \WP_REST_Response
    {
        $message  = self::oauth_off_message();
        $response = new \WP_REST_Response(
            [
                'error'             => 'oauth_disabled',
                'error_description' => $message,
            ],
            404
        );

        if ('GET' === $request->get_method() && ! wp_is_json_request()) {
            $page = self::oauth_off_page($message);
            $response->header('Content-Type', 'text/html; charset=' . get_option('blog_charset'));
            add_filter(
                'rest_pre_serve_request',
                static function ($served) use ($page) {
                    if ($served) {
                        return $served;
                    }
                    echo $page; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in oauth_off_page().
                    return true;
                }
            );
        }

        return $response;
    }

    /** What the authorization address says while OAuth is off. */
    public static function oauth_off_message(): string
    {
        return __('OAuth is off for this site (the default), so WPMCP has no sign-in service here and a custom connector cannot connect.', 'wpmcp')
            . ' ' . \WPMCP\Connect\Client_Config_Generator::oauth_switch_on();
    }

    /** The HTML page a browser sees at the authorization address while OAuth is off. */
    public static function oauth_off_page(string $message): string
    {
        $title = __('OAuth is off', 'wpmcp');

        return '<!doctype html><html><head><meta charset="' . esc_attr(get_option('blog_charset')) . '">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . esc_html($title) . '</title></head>'
            . '<body style="font-family: sans-serif; max-width: 40em; margin: 3em auto; padding: 0 1em; line-height: 1.5;">'
            . '<h1>' . esc_html($title) . '</h1>'
            . '<p>' . esc_html($message) . '</p>'
            . '</body></html>';
    }

    public function token(\WP_REST_Request $request): \WP_REST_Response
    {
        $result = Token_Grant::exchange($request->get_params());

        if (is_wp_error($result)) {
            return self::error_response($result, 400);
        }

        return new \WP_REST_Response($result, 200);
    }

    /**
     * RFC 7009 token revocation (Token_Revocation): 200 with an empty body
     * for every token, the caller's own (revoked) and any other (untouched)
     * alike; invalid_client (401) when client authentication fails;
     * invalid_request (400) without a token.
     */
    public function revoke(\WP_REST_Request $request): \WP_REST_Response
    {
        $result = Token_Revocation::revoke($request->get_params());

        if (is_wp_error($result)) {
            return self::error_response($result, 'invalid_client' === $result->get_error_code() ? 401 : 400);
        }

        return new \WP_REST_Response(null, 200);
    }

    private static function error_response(\WP_Error $error, int $status): \WP_REST_Response
    {
        $body = [
            'error'             => $error->get_error_code(),
            'error_description' => $error->get_error_message(),
        ];
        // A refusal that says where to fix it (issue #1291) also carries
        // the links as fields, so an app can show them as links.
        $data = $error->get_error_data();
        foreach ([ 'connection_url', 'mcp_url' ] as $key) {
            if (is_array($data) && is_string($data[ $key ] ?? null)) {
                $body[ $key ] = $data[ $key ];
            }
        }

        return new \WP_REST_Response($body, $status);
    }

    /** The site's own origin, used as the OAuth issuer. The protected resource is Mcp_Resource::canonical(). */
    private static function issuer(): string
    {
        return untrailingslashit(home_url());
    }

    /**
     * Caller identity key for the DCR rate limiter. The socket address by
     * default, so a client-supplied header cannot choose its own budget.
     * A site whose proxy rewrites every connection to one address can name
     * one $_SERVER key with wpmcp_oauth_client_ip_header (for example
     * HTTP_CF_CONNECTING_IP). That value is used only when it is a single
     * valid IP. A missing filter, a bad name, or a value that is not an IP
     * leaves the key on REMOTE_ADDR.
     */
    private static function client_key(): string
    {
        $header_ip = self::proxy_header_ip();
        $remote = self::server_ip('REMOTE_ADDR');
        $ip = '' !== $header_ip ? $header_ip : $remote;

        return 'ip:' . ('' !== $ip ? $ip : 'unknown');
    }

    /** The opt-in proxy header when it names one valid IP, otherwise nothing. */
    private static function proxy_header_ip(): string
    {
        $name = apply_filters('wpmcp_oauth_client_ip_header', '');
        if (! is_string($name) || 1 !== preg_match('/\AHTTP_[A-Z0-9_]+\z/', $name)) {
            return '';
        }

        return self::server_ip($name);
    }

    /** $_SERVER[$key] when it is a string holding one valid IP, otherwise nothing. */
    private static function server_ip(string $key): string
    {
        if (! isset($_SERVER[ $key ]) || ! is_string($_SERVER[ $key ])) {
            return '';
        }
        $ip = filter_var(wp_unslash($_SERVER[ $key ]), FILTER_VALIDATE_IP);

        return is_string($ip) ? $ip : '';
    }
}
