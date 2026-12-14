<?php

namespace WPMCP\Auth;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * RFC 7591 Dynamic Client Registration request handler: the REST layer
 * (Registration_Endpoint) hands this the decoded request body plus a caller
 * identity key, and this validates redirect_uris, enforces a dedicated
 * registration rate limit, enforces Client_Store's total-client cap, and
 * records the outcome to the governance audit log under ability
 * 'oauth/register' (never the secret; only the allow/deny outcome and
 * identity key are ever written).
 *
 * Only registrations that add a client row are charged to the rate limit;
 * a repeat registration that Client_Store::create() folds onto the caller's
 * existing row is not (see register()).
 *
 * The registration rate limit is a self-contained fixed-window transient
 * counter, deliberately NOT WPMCP\RateLimit\Rate_Limiter: that class's
 * check() has no way to use a different limit/window than the shared
 * wpmcp_rate_limit filters, and DCR needs its own budget decoupled from the
 * general per-ability throttle (used post-auth by Registrar), since
 * registration happens before any WP user/client identity exists and is
 * keyed on whatever caller identity is available (the remote IP in
 * production) via its own filters (wpmcp_oauth_registration_rate_limit and
 * _window) so site owners can tune DCR abuse resistance independently of
 * tool-call throttling.
 *
 * A second counter, keyed global, shares that same window. Its default is
 * 30 new registrations an hour for the whole site, tunable with
 * wpmcp_oauth_registration_global_limit. Rotating the caller key cannot
 * spend past it. Either budget being spent denies registration_rate_limited.
 * Only attempts within the caller's own budget count toward the site-wide
 * one, so a single caller cannot use it up for everyone else.
 */
class Client_Registration
{
    private const DEFAULT_LIMIT        = 5;
    private const DEFAULT_GLOBAL_LIMIT = 30;
    private const DEFAULT_WINDOW       = 3600;
    private const KEY_PREFIX           = 'wpmcp_oauth_dcr_';

    private const MAX_CLIENT_NAME_BYTES = 200;

    private const MAX_REDIRECT_URIS = 10;

    private const MAX_REDIRECT_URI_BYTES = 2048;

    /** Test seam: force the current time, mirroring Rate_Limiter's clock override. */
    private static $clock_override = null;

    public static function set_clock_override(?callable $clock): void
    {
        self::$clock_override = $clock;
    }

    private static function now(): int
    {
        return null !== self::$clock_override ? (int) (self::$clock_override)() : time();
    }

    /**
     * @param array $params Decoded request body; expects 'client_name' and
     *                       'redirect_uris' (string[]).
     * @param string $client_key Caller identity to key the registration rate
     *                            limit on (e.g. 'ip:1.2.3.4').
     * @return array<string, mixed>|\WP_Error The RFC 7591 section 3.2.1
     *               client information response; see response().
     */
    public static function register(array $params, string $client_key): array|\WP_Error
    {
        $raw_redirect_uris = $params['redirect_uris'] ?? [];
        if (! is_array($raw_redirect_uris)) {
            return self::deny('invalid_redirect_uri', 'redirect_uris must be an array of strings.');
        }
        if (count($raw_redirect_uris) > self::MAX_REDIRECT_URIS) {
            return self::deny('invalid_redirect_uri', 'At most 10 redirect_uris are allowed.');
        }
        foreach ($raw_redirect_uris as $uri) {
            if (! is_string($uri) && ! is_numeric($uri)) {
                return self::deny('invalid_redirect_uri', 'Every redirect_uri must be a string.');
            }
            if (strlen((string) $uri) > self::MAX_REDIRECT_URI_BYTES) {
                return self::deny('invalid_redirect_uri', 'Every redirect_uri must be at most 2048 bytes.');
            }
        }

        $redirect_uris = array_values(array_filter(array_map('strval', $raw_redirect_uris)));
        if ([] === $redirect_uris) {
            return self::deny('invalid_redirect_uri', 'At least one redirect_uri is required.');
        }
        foreach ($redirect_uris as $uri) {
            if (! Redirect_Uri_Validator::is_valid($uri)) {
                return self::deny('invalid_redirect_uri', "redirect_uri \"{$uri}\" is not a valid absolute HTTPS (or loopback) URI.");
            }
        }

        // The name is shown on the consent screen, so it gets the same
        // 200-byte cap as a CIMD document's name and is stored as plain text.
        $client_name = is_scalar($params['client_name'] ?? null) ? (string) $params['client_name'] : '';
        if (strlen($client_name) > self::MAX_CLIENT_NAME_BYTES) {
            return self::deny('invalid_client_metadata', 'client_name must be at most 200 bytes.');
        }
        $client_name = sanitize_text_field($client_name);

        // Only a registration that adds a row is charged to the rate limit.
        // MCP clients re-run registration on every connect, and a repeat
        // that create() folds onto the caller's own existing row adds
        // nothing to the store, so counting it would refuse a client that
        // merely reconnected a few times in an hour.
        if (null === Client_Store::reusable_client_id($client_name, $redirect_uris, $client_key) && ! self::rate_limit_check($client_key)) {
            return self::deny('registration_rate_limited', 'Too many client registration attempts. Try again later.');
        }

        // Opportunistic, throttled housekeeping (issue #133): DCR is the
        // one endpoint whose whole job is to add rows, so it is the right
        // place to also pay off expired tokens/codes and orphan clients
        // before the cap check below can be tripped by dead bookkeeping.
        Oauth_Gc::run_throttled();

        try {
            // $client_key is threaded through so the dedup fingerprint is
            // bound to the registering caller; see Client_Store::create().
            $created = Client_Store::create([$client_name], $redirect_uris, $client_key);
        } catch (\RuntimeException $e) {
            return self::deny('client_cap_reached', 'The maximum number of registered OAuth clients has been reached.');
        }

        self::audit(true);

        return self::response($created, $params);
    }

    /**
     * The RFC 7591 section 3.2.1 client information response: the issued
     * credentials plus the client metadata as registered. Clients validate
     * this reply against the metadata they sent (the MCP TypeScript SDK
     * parses it with a schema that requires redirect_uris), so returning
     * only client_id and client_secret makes them abandon the connection.
     *
     * The values are what the server holds, not an echo of the request: the
     * stored redirect URIs and name, the grant and response types the
     * server supports, and client_secret_post, the one way the token
     * endpoint accepts a secret. scope is the requested scope reduced to the
     * values this server knows, and is left out when none was asked for.
     * client_secret_expires_at 0 means the secret does not expire.
     *
     * @param array{client_id: string, client_secret: string} $created
     * @param array<mixed> $params The decoded registration request.
     * @return array<string, mixed>
     */
    private static function response(array $created, array $params): array
    {
        $record = Client_Store::get($created['client_id']) ?? [];
        $issued = $record['created_at'] ?? null;
        $uris   = is_array($record['redirect_uris'] ?? null) ? $record['redirect_uris'] : [];

        $response = [
            'client_id'                  => $created['client_id'],
            'client_secret'              => $created['client_secret'],
            'client_id_issued_at'        => is_int($issued) ? $issued : time(),
            'client_secret_expires_at'   => 0,
            'redirect_uris'              => array_values(array_filter($uris, 'is_string')),
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
        ];

        $name = is_string($record['client_name'] ?? null) ? $record['client_name'] : '';
        if ('' !== $name) {
            $response['client_name'] = $name;
        }

        $scope = self::registered_scope($params['scope'] ?? null);
        if ('' !== $scope) {
            $response['scope'] = $scope;
        }

        return $response;
    }

    /** The requested scope string reduced to the scope values this server supports. */
    private static function registered_scope(mixed $requested): string
    {
        if (! is_string($requested)) {
            return '';
        }

        $tokens = preg_split('/\s+/', trim($requested));
        $known  = array_values(array_unique(array_intersect(is_array($tokens) ? $tokens : [], Mcp_Resource::SCOPES_SUPPORTED)));

        return implode(' ', $known);
    }

    private static function deny(string $code, string $message, array $data = []): \WP_Error
    {
        self::audit(false);
        return new \WP_Error($code, $message, $data);
    }

    private static function audit(bool $allowed): void
    {
        try {
            Governance_Audit_Log::record('oauth/register', 'none', $allowed);
        } catch (\Throwable $e) {
            // Auditing must never break the registration outcome it is observing.
        }
    }

    private static function limit(): int
    {
        return (int) apply_filters('wpmcp_oauth_registration_rate_limit', self::DEFAULT_LIMIT);
    }

    /**
     * Site-wide new registrations allowed in the current window. A filtered
     * value that is not numeric falls back to the default of 30; zero or a
     * negative number refuses every new registration.
     */
    private static function global_limit(): int
    {
        $limit = apply_filters('wpmcp_oauth_registration_global_limit', self::DEFAULT_GLOBAL_LIMIT);

        return is_numeric($limit) ? (int) $limit : self::DEFAULT_GLOBAL_LIMIT;
    }

    /**
     * The registration window in seconds: 1 to Transients::MAX_TTL (7 days);
     * a filtered value that is not a positive number falls back to the
     * default hour.
     * The count lives in a transient set with this window as its lifetime,
     * which Transients caps at 7 days (wpmcp-pro#292); a longer filtered
     * window is therefore treated as 7 days, so the bucket and the count's
     * lifetime always agree and a window is never cut short partway through.
     */
    private static function window(): int
    {
        $window = apply_filters('wpmcp_oauth_registration_rate_limit_window', self::DEFAULT_WINDOW);

        $window = is_numeric($window) ? (int) $window : 0;

        return $window > 0 ? min(\WPMCP\Transients::MAX_TTL, $window) : self::DEFAULT_WINDOW;
    }

    /**
     * True when both the per-key budget and the site-wide budget still have
     * room. The site-wide counter is charged only for an attempt the per-key
     * budget lets through, so one caller retrying past its own limit cannot
     * spend the site's budget and lock every other client out of
     * registration for the rest of the window (wpmcp-pro#526).
     */
    private static function rate_limit_check(string $client_key): bool
    {
        $window = self::window();
        $bucket = (int) floor(self::now() / $window);

        if (! self::charge(md5($client_key . ':' . $bucket), self::limit(), $window)) {
            return false;
        }

        return self::charge('global:' . $bucket, self::global_limit(), $window);
    }

    /**
     * Increments one fixed-window counter, the transient KEY_PREFIX . $suffix,
     * and reports whether it is still within $limit. The name is built here
     * so every counter stays under KEY_PREFIX (Data_Registry, wpmcp-pro#667).
     */
    private static function charge(string $suffix, int $limit, int $window): bool
    {
        $transient = self::KEY_PREFIX . $suffix;
        $stored    = get_transient($transient);
        $count     = is_numeric($stored) ? (int) $stored : 0;
        $count++;
        \WPMCP\Transients::set($transient, $count, $window);

        return $count <= $limit;
    }
}
