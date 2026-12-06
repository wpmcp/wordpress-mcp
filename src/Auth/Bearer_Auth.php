<?php

namespace WPMCP\Auth;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Wires Token_Store::validate() (the OAuth bearer-token-validation helper,
 * issue #43) into WordPress's own determine_current_user filter -- the same
 * seam WP core's Application Passwords feature uses to authenticate REST
 * requests from a header instead of a cookie. Registrar's existing
 * permission_callback already calls current_user_can($a->capability); once
 * this filter resolves an OAuth Bearer token to its bound WP user id, that
 * check (and every other current_user_can()/wp_get_current_user() call for
 * the rest of the request) sees that user automatically, with no change to
 * Registrar itself.
 *
 * Gated by OAuth_Config::is_enabled(): resolve() reads the Authorization
 * header at all ONLY when the subsystem is enabled, so a default (disabled)
 * install's unauthenticated-in-dev behavior -- and every other auth path --
 * is completely unaffected.
 *
 * Audience binding (RFC 8707): a token is honoured ONLY on requests that
 * target the MCP endpoint it was issued for (Mcp_Resource). On any other
 * request (the core REST API, admin-ajax, the front end) the header is not
 * even looked up and the incoming user id passes through unchanged, so a
 * leaked MCP token is not a credential for the rest of the site. In-process
 * dispatch during an MCP request (the adapter's own tool calls, any
 * rest_do_request passthrough) runs after this filter has already resolved
 * the user for that request, so it is unaffected.
 *
 * Unauthenticated (401) responses from the MCP route carry a
 * `WWW-Authenticate: Bearer resource_metadata="..."` challenge (RFC 9728
 * section 5.1) so a client can discover the authorization server from the
 * failure itself.
 *
 * Scope note: this wires user IDENTITY resolution and remembers the
 * validated record (current_token()). The token's scope is enforced by
 * Client_Access from Registrar's permission decision (issue #454): a
 * read-only (`mcp:read`) connection may run read abilities only, and a
 * connection bound to a scoped identity acts as it. Nothing a token grants
 * is ever broader than the underlying WP user's capabilities.
 */
class Bearer_Auth
{
    /**
     * The record of the bearer token that authenticated THIS request, or
     * null when the request was not bearer-authenticated.
     *
     * resolve() clears it on entry, not only on a failed validation, so the
     * invariant holds in a process that resolves more than once (WP-CLI, a
     * wp_set_current_user() re-resolution, a batch or test run): a caller
     * presenting no token must never inherit the previous caller's record.
     *
     * Kept because resolve() returns only the user id: layers above need
     * the token's client_id to decide what else the caller is (issue #130
     * looks it up against the stored gateway credential to bind the request
     * to a named Identity). Deliberately the client_id and scope only,
     * never the token, and never written from anything but a successful
     * Token_Store::validate().
     *
     * @var array{client_id: string, user_id: int, scope: string}|null
     */
    private static ?array $current = null;

    /**
     * Why THIS request's bearer token was refused, when it was refused
     * because its client was revoked, blocked or is waiting for approval
     * (Token_Store::cut_off_reason(), issue #1291), else null. Cleared on
     * every resolve() like $current.
     */
    private static ?string $refusal = null;

    /** @return array{client_id: string, user_id: int, scope: string}|null */
    public static function current_token(): ?array
    {
        return self::$current;
    }

    /** The client_id that authenticated this request, or '' when none did. */
    public static function current_client_id(): string
    {
        return (string) (self::$current['client_id'] ?? '');
    }

    /**
     * Forget the request-scoped token record, for a layer that logs the
     * request out after the fact (issue #130's gateway surface check).
     */
    public static function forget_current(): void
    {
        self::$current = null;
        self::$refusal = null;
    }

    /**
     * Test seam: stands in for getallheaders(), which the CLI SAPI that runs
     * the tests does not define.
     *
     * @var (callable(): array<string, string>)|null
     */
    private static $headers_override = null;

    /** Test seam: forget the request-scoped token record. */
    public static function reset_for_tests(): void
    {
        self::forget_current();
        self::$headers_override = null;
    }

    /**
     * Test seam: the request headers getallheaders() would return.
     *
     * @param (callable(): array<string, string>)|null $headers
     */
    public static function set_headers_override(?callable $headers): void
    {
        self::$headers_override = $headers;
    }

    public function register(): void
    {
        add_filter('determine_current_user', [self::class, 'resolve'], 20);
        add_filter('rest_authentication_errors', [self::class, 'authentication_error'], 95);
        add_filter('rest_post_dispatch', [self::class, 'add_challenge_header'], 10, 3);
        // A 401 for a Basic credential while Application Passwords are off says so (issue #883).
        add_filter('rest_post_dispatch', [App_Passwords_Status::class, 'explain_unauthorized'], 11, 3);
    }

    /**
     * @param int|false $incoming_user_id Whatever a higher-priority
     *                                    determine_current_user listener (or
     *                                    WordPress's own cookie auth) has
     *                                    already resolved; passed through
     *                                    unchanged whenever this filter has
     *                                    nothing to add.
     * @return int|false
     */
    public static function resolve($incoming_user_id)
    {
        self::$current = null;
        self::$refusal = null;

        if (! OAuth_Config::is_enabled()) {
            return $incoming_user_id;
        }

        if (! Mcp_Resource::request_targets_resource()) {
            return $incoming_user_id;
        }

        $token = self::bearer_token_from_request();
        if (null === $token) {
            return $incoming_user_id;
        }

        $record = Token_Store::validate($token);
        if (null === $record || ! Mcp_Resource::matches((string) $record['resource'])) {
            self::$refusal = null === $record ? Token_Store::refusal_reason($token) : null;
            self::audit(false);
            return $incoming_user_id;
        }

        /**
         * Last refusal on an otherwise valid token, for listeners that know
         * something about the CALLER this store cannot: issue #130's gateway
         * credential is only allowed on the MCP transport surface, so it
         * refuses itself here rather than authenticating an administrator on
         * /wp/v2/users. A listener may only refuse; it can never turn an
         * invalid token into a valid one, because this runs after validate().
         *
         * @param bool  $accepted Whether the validated token authenticates this request.
         * @param array $record   { client_id, user_id, scope } of the validated token.
         */
        if (! apply_filters('wpmcp_bearer_token_accepted', true, $record)) {
            self::audit(false);
            return $incoming_user_id;
        }

        self::$current = $record;

        self::audit(true);

        return $record['user_id'];
    }

    /**
     * rest_authentication_errors: a request whose bearer token was refused
     * because its client was revoked, blocked or is waiting for approval
     * (issue #1291) fails with an RFC 6750 invalid_token 401 whose message
     * says what to do, instead of running unauthenticated. Another
     * listener's decision, and a request some other credential
     * authenticated, are left alone.
     *
     * @param mixed $result A WP_Error, true or null from earlier listeners.
     */
    public static function authentication_error(mixed $result): mixed
    {
        if (null !== $result || 0 !== get_current_user_id() || null === self::$refusal) {
            return $result;
        }

        return new \WP_Error('invalid_token', Token_Store::cut_off_message(self::$refusal), [ 'status' => 401 ] + Token_Store::cut_off_links());
    }

    /**
     * rest_post_dispatch: attach the RFC 9728 resource-metadata challenge to
     * a 401 from the MCP route, so a client that connected without (or with
     * an expired) token learns where to authorize.
     *
     * @param mixed            $response
     * @param mixed            $server
     * @param \WP_REST_Request $request
     * @return mixed
     */
    public static function add_challenge_header($response, $server, $request)
    {
        if (! $response instanceof \WP_HTTP_Response || 401 !== $response->get_status()) {
            return $response;
        }
        if (! is_object($request) || ! method_exists($request, 'get_route') || ! Mcp_Resource::is_route((string) $request->get_route())) {
            return $response;
        }
        if (! OAuth_Config::is_enabled()) {
            return $response;
        }

        $challenge = 'Bearer resource_metadata="' . Mcp_Resource::metadata_url() . '"';
        if (null !== self::$refusal) {
            // RFC 6750 3.1: invalid_token tells the client to get a new
            // token; the description says what the person has to do.
            $challenge = sprintf(
                'Bearer error="invalid_token", error_description="%s", resource_metadata="%s"',
                self::quoted_text(Token_Store::cut_off_message(self::$refusal)),
                Mcp_Resource::metadata_url()
            );
        }
        $response->header('WWW-Authenticate', $challenge);

        return $response;
    }

    /**
     * $text as an RFC 6750 error_description: printable ASCII without '"'
     * or '\\'. Accents are dropped, quotes become apostrophes and anything
     * else outside the range is removed; the JSON body keeps the full text.
     */
    public static function quoted_text(string $text): string
    {
        $text = str_replace([ '"', '\\' ], [ "'", '/' ], remove_accents($text));

        return (string) preg_replace('/[^\x20-\x7E]/', '', $text);
    }

    private static function bearer_token_from_request(): ?string
    {
        $header = sanitize_text_field(self::authorization_header());
        if (! str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $token = trim(substr($header, strlen('Bearer ')));

        return '' === $token ? null : $token;
    }

    /**
     * The request's Authorization header, wherever the server put it.
     *
     * PHP fills HTTP_AUTHORIZATION itself only on some setups. Apache with
     * CGI or FastCGI drops the header unless a rewrite rule passes it on,
     * and after such a rule it often arrives as REDIRECT_HTTP_AUTHORIZATION;
     * where neither is set, getallheaders() can still see it (Apache module,
     * FPM). Without these fallbacks every bearer token on those hosts looks
     * absent and each MCP call is answered as unauthenticated.
     */
    private static function authorization_header(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the caller (sanitize_text_field) once, whichever source the header came from.
            $value = isset($_SERVER[ $key ]) && is_string($_SERVER[ $key ]) ? wp_unslash($_SERVER[ $key ]) : '';
            if ('' !== $value) {
                return $value;
            }
        }

        if (null !== self::$headers_override) {
            $headers = (self::$headers_override)();
        } else {
            $headers = function_exists('getallheaders') ? getallheaders() : [];
        }

        foreach ($headers as $name => $value) {
            if (is_string($name) && 0 === strcasecmp($name, 'Authorization') && is_string($value)) {
                return $value;
            }
        }

        return '';
    }

    private static function audit(bool $allowed): void
    {
        try {
            Governance_Audit_Log::record('oauth/validate', 'none', $allowed);
        } catch (\Throwable $e) {
            // Auditing must never break the authentication outcome it is observing.
        }
    }
}
