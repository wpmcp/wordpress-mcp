<?php

namespace WPMCP\Auth;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The authorization_code grant exchange (RFC 6749 4.1.3), PKCE-bound per RFC
 * 7636 (OAuth 2.1 makes this mandatory, S256-only -- see PKCE::verify()).
 * The REST token endpoint hands this the decoded request body and this does
 * everything the exchange step is responsible for: redeem the code (single-
 * use, short-lived -- Code_Store::consume() enforces both), verify the PKCE
 * verifier against the challenge the code was issued with, confirm the
 * presented client_id and redirect_uri match what the code was bound to, and
 * mint a bearer access token. Every outcome is recorded to the governance
 * audit log under ability 'oauth/token' with only the allow/deny outcome and
 * client_id, never the code, secret, or the minted token.
 *
 * Client authentication happens FIRST, before the code is ever consumed:
 * every client this plugin registers via DCR is issued a secret
 * (Client_Store::create() has no "public client" mode yet), so its
 * client_secret is required and verified here; a Client ID Metadata
 * Document client authenticates as its document declares (see
 * authenticate()); and a request that fails
 * client authentication must not burn the code (Code_Store::consume() is
 * single-use, so checking auth first preserves the code for a legitimate
 * retry). This uses the distinct RFC 6749 'invalid_client' error code, since
 * that failure is meaningfully different from an invalid/expired/mismatched
 * grant.
 *
 * Every OTHER rejection (bad/expired/replayed code, wrong redirect_uri,
 * wrong verifier) intentionally returns the single generic 'invalid_grant'
 * code rather than a more specific one per reason, so a caller probing the
 * endpoint (who has already authenticated as a real client) cannot use
 * varying error codes to distinguish "code doesn't exist" from "wrong
 * verifier" from "wrong redirect_uri" -- that distinction is exactly the
 * kind of oracle an attacker attempting to brute force or hijack a code
 * would want. The refresh_token grant added in issue #133 answers to the
 * same rule: unknown, expired, wrong-client and reused-past-grace all come
 * back as a flat 'invalid_grant'.
 *
 * REFRESH GRANT (issue #133). A successful authorization_code exchange now
 * also mints a refresh token, and both tokens are stamped with the same
 * grant chain id so a later breach can be unwound as a unit. The
 * refresh_token grant rotates: each redemption returns a new access token
 * AND a new refresh token in the same chain. Reliability and safety are
 * reconciled in Refresh_Token_Store, whose docblock has the three-state
 * model (fresh / in grace / burned) -- the short version is that a
 * dropped-response retry is forgiven for a couple of minutes, and a reuse
 * after that revokes the whole chain, access tokens included.
 *
 * SCOPE (issue #454). A refresh carries the redeemed record's scope forward,
 * so a read-only grant stays read-only for its whole chain. A `scope`
 * parameter may narrow a full chain to `mcp:read`; asking a read-only chain
 * for more is refused with 'invalid_scope' before the token is rotated.
 *
 * AUDIENCE (RFC 8707). Codes, access tokens and refresh tokens are all bound
 * to the MCP endpoint (Mcp_Resource). A `resource` parameter naming anything
 * else is refused with 'invalid_target' before any state changes, and a
 * refresh carries the redeemed record's audience forward unchanged.
 */
class Token_Grant
{
    /**
     * @param array $params Decoded token request body.
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}|\WP_Error
     */
    public static function exchange(array $params): array|\WP_Error
    {
        $grant_type = (string) ($params['grant_type'] ?? '');
        if (! in_array($grant_type, ['authorization_code', 'refresh_token'], true)) {
            return new \WP_Error(
                'unsupported_grant_type',
                'Only the authorization_code and refresh_token grant types are supported.'
            );
        }

        $client_id     = (string) ($params['client_id'] ?? '');
        $client_secret = (string) ($params['client_secret'] ?? '');
        $assertion     = self::assertion($params);
        if ('' === $client_id && is_string($assertion)) {
            // RFC 7523 3.1: client_id may be omitted; the assertion names
            // the client, and authenticate() then verifies that claim.
            $client_id = (string) Client_Assertion::unverified_issuer($assertion);
        }

        $cut_off = 'refresh_token' === $grant_type ? self::cut_off_refusal($params, $client_id) : null;
        if (null !== $cut_off) {
            self::audit(false, $client_id);
            return $cut_off;
        }

        $authenticated = self::authenticate($client_id, $client_secret, $assertion);
        if (is_wp_error($authenticated)) {
            self::audit(false, $client_id);
            return $authenticated;
        }

        // RFC 8707: a resource sent to the token endpoint must name the
        // audience the grant is bound to. Every grant this server issues is
        // bound to the MCP endpoint, so anything else is refused up front,
        // before a code is spent or a refresh token rotated.
        if (array_key_exists('resource', $params) && null === Mcp_Resource::resolve_requested($params['resource'])) {
            self::audit(false, $client_id);
            return self::invalid_target();
        }

        $result = 'refresh_token' === $grant_type
            ? self::refresh($params, $client_id)
            : self::authorization_code($params, $client_id);

        // Opportunistic, throttled housekeeping (issue #133). Runs after
        // client authentication so an unauthenticated caller cannot use the
        // endpoint to trigger store rewrites, and after the grant (issue
        // #1291): run before it, the orphan sweep could remove the row of
        // the very client being granted, which holds no token yet, and the
        // fresh token would then be refused as a revoked client's.
        Oauth_Gc::run_throttled();

        return $result;
    }

    /**
     * Authenticate the client of a token-endpoint-shaped request (client_id
     * with client_secret, a public metadata document client, or a client
     * assertion), exactly as exchange() does. Used by the revocation
     * endpoint (wpmcp-pro#230), which RFC 7009 has authenticate clients the
     * way the token endpoint does.
     *
     * @param array<mixed> $params
     * @return string|\WP_Error The authenticated client_id, or invalid_client.
     */
    public static function authenticate_client(array $params): string|\WP_Error
    {
        $client_id     = is_string($params['client_id'] ?? null) ? $params['client_id'] : '';
        $client_secret = is_string($params['client_secret'] ?? null) ? $params['client_secret'] : '';
        $assertion     = self::assertion($params);
        if ('' === $client_id && is_string($assertion)) {
            $client_id = (string) Client_Assertion::unverified_issuer($assertion);
        }
        if ('' === $client_id) {
            return new \WP_Error('invalid_client', 'Client authentication failed.');
        }

        $authenticated = self::authenticate($client_id, $client_secret, $assertion);

        return is_wp_error($authenticated) ? $authenticated : $client_id;
    }

    /**
     * How a client proves itself (issues #388, #1098). A DCR row always
     * wins and needs its secret, so a URL-shaped id can never borrow a CIMD
     * path to skip a secret it was issued. A Client ID Metadata Document
     * client must be admitted (not denied, and approved when the site
     * requires approval) and then authenticates exactly the way its
     * document declared, never another way:
     *
     *  - "none": no secret and no assertion; the code it redeems is
     *    PKCE-bound;
     *  - "private_key_jwt": a client assertion Client_Assertion verifies,
     *    and no secret. PKCE still applies to the code on top.
     *
     * Every refusal is 'invalid_client' and happens before a code is spent.
     *
     * @param string|\WP_Error|null $assertion From assertion().
     */
    private static function authenticate(string $client_id, string $client_secret, string|\WP_Error|null $assertion): bool|\WP_Error
    {
        $refused = new \WP_Error('invalid_client', 'Client authentication failed.');

        if (is_wp_error($assertion)) {
            return $assertion;
        }

        if (null !== Client_Store::get($client_id)) {
            return null === $assertion && Client_Store::verify_secret($client_id, $client_secret) ? true : $refused;
        }

        if ('' !== $client_secret || ! Client_Metadata_Document::is_admitted($client_id)) {
            return $refused;
        }

        $auth = Client_Metadata_Document::auth_of($client_id);

        if ('none' === $auth['auth_method']) {
            return null === $assertion ? true : $refused;
        }

        if (Client_Assertion::METHOD !== $auth['auth_method'] || null === $assertion) {
            return $refused;
        }

        $verified = Client_Assertion::verify($assertion, $client_id, $auth);

        return is_wp_error($verified)
            ? new \WP_Error('invalid_client', 'Client authentication failed: ' . $verified->get_error_message())
            : true;
    }

    /**
     * The refusal of a refresh by a client that was revoked, blocked or is
     * waiting for approval (issue #1291), or null to go on as usual. It is
     * invalid_grant, so the app drops the refresh token and starts a new
     * authorization, and its description says what the person has to do.
     *
     * Only for a client whose state is known: a metadata document client
     * (its client_id is a public URL, and /authorize already says when it
     * is blocked), or a client that presents one of its own refresh tokens:
     * one still stored, or one that Revoke, Block or Forget removed (issue
     * #1349, Refresh_Token_Store::was_cut_off()). Before that, a registered
     * client lost its registration and its tokens to the same Revoke click,
     * so its refresh could only fail client authentication.
     * Any other unknown client_id still fails client authentication as
     * invalid_client, so this is no oracle for made-up ids.
     *
     * @param array<mixed> $params
     */
    private static function cut_off_refusal(array $params, string $client_id): ?\WP_Error
    {
        $reason = Token_Store::cut_off_reason($client_id);
        if (null === $reason) {
            return null;
        }

        $known = Client_Metadata_Document::looks_like_url($client_id) && Client_Metadata_Document::is_enabled();
        if (! $known) {
            $presented = is_string($params['refresh_token'] ?? null) ? $params['refresh_token'] : '';
            $known     = '' !== $presented && (null !== Refresh_Token_Store::scope_of($presented, $client_id) || Refresh_Token_Store::was_cut_off($presented, $client_id));
        }

        return $known ? new \WP_Error('invalid_grant', Token_Store::cut_off_message($reason), Token_Store::cut_off_links()) : null;
    }

    /**
     * The RFC 7523 client assertion in a token request: null when none was
     * sent, the JWT string, or an error when the parameters are malformed
     * (a wrong assertion type, or only one of the pair).
     *
     * @param array<mixed> $params
     */
    private static function assertion(array $params): string|\WP_Error|null
    {
        $type      = $params['client_assertion_type'] ?? null;
        $assertion = $params['client_assertion'] ?? null;

        if (null === $type && null === $assertion) {
            return null;
        }
        if (Client_Assertion::ASSERTION_TYPE !== $type || ! is_string($assertion) || '' === $assertion) {
            return new \WP_Error('invalid_client', 'Client authentication failed: client_assertion_type must be ' . Client_Assertion::ASSERTION_TYPE . ' with a client_assertion.');
        }

        return $assertion;
    }

    /**
     * The RFC 6749 4.1.3 authorization_code exchange, PKCE-verified.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}|\WP_Error
     */
    private static function authorization_code(array $params, string $client_id): array|\WP_Error
    {
        $code = (string) ($params['code'] ?? '');
        if ('' === $code) {
            return self::deny($client_id);
        }

        // Gateway policy (issue #142): the gateway client's only credential
        // is the chain gateway-provision mints locally. It never completes
        // an interactive authorization, so a code presented by it is refused
        // before the code is consumed.
        if (Client_Store::is_protected($client_id)) {
            return self::deny($client_id);
        }

        $record = Code_Store::consume($code);
        if (null === $record) {
            return self::deny($client_id);
        }

        if ($client_id !== $record['client_id']) {
            return self::deny($client_id);
        }

        $redirect_uri = (string) ($params['redirect_uri'] ?? '');
        if ($redirect_uri !== $record['redirect_uri']) {
            return self::deny($client_id);
        }

        $verifier = (string) ($params['code_verifier'] ?? '');
        if (! PKCE::verify($verifier, $record['code_challenge'], $record['code_challenge_method'])) {
            return self::deny($client_id);
        }

        // The 'gateway' scope is reserved (issue #142). /authorize accepts
        // the scope string from the client verbatim, so without this any DCR
        // client could ask for 'gateway' and walk away with a session that
        // carries the gateway refresh TTL. Same flat invalid_grant as every
        // other rejection, so the reservation is not an oracle.
        if (Refresh_Token_Store::is_gateway_scope((string) $record['scope'])) {
            return self::deny($client_id);
        }

        $resource = (string) ($record['resource'] ?? Mcp_Resource::canonical());
        if (! Mcp_Resource::matches($resource)) {
            self::audit(false, $client_id);
            return self::invalid_target();
        }

        self::audit(true, $client_id);

        return self::mint(
            $client_id,
            (int) $record['user_id'],
            (string) $record['scope'],
            Refresh_Token_Store::new_chain_id(),
            false,
            $resource
        );
    }

    /**
     * The RFC 6749 6 refresh_token grant, with rotation. The presented
     * token is bound to the authenticated client before any state change,
     * so a guessed token cannot be burned by a caller who does not own it.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}|\WP_Error
     */
    private static function refresh(array $params, string $client_id): array|\WP_Error
    {
        $presented = (string) ($params['refresh_token'] ?? '');
        if ('' === $presented) {
            return self::deny($client_id);
        }

        // Issue #454: a refresh may keep or narrow the granted scope, never
        // widen it (RFC 6749 section 6). Checked before redeem() so a
        // refused request does not rotate the token.
        $requested = is_string($params['scope'] ?? null) ? (string) $params['scope'] : '';
        $original  = Refresh_Token_Store::scope_of($presented, $client_id);
        if (null !== $original && ! Client_Access::refresh_scope_allowed($original, $requested)) {
            self::audit(false, $client_id);
            return new \WP_Error('invalid_scope', 'The requested scope exceeds the scope originally granted.');
        }

        $outcome = Refresh_Token_Store::redeem($presented, $client_id);
        $status  = (string) $outcome['status'];

        if ('reuse_detected' === $status) {
            // The chain is already revoked by redeem(); this records the
            // detection under its own ability name so a site owner can
            // find it in the governance audit log without guessing.
            self::audit(false, $client_id, 'oauth/refresh-reuse');
            return self::invalid_grant();
        }

        // Everything else, including 'race_lost' (a concurrent redemption
        // of the same token already minted this rotation's pair), is a flat
        // invalid_grant.
        if ('ok' !== $status && 'grace' !== $status) {
            return self::deny($client_id);
        }

        $record   = $outcome['record'];
        $user_id  = (int) $record['user_id'];
        $chain_id = (string) ($record['chain_id'] ?? '');

        // Gateway policy (issue #142), both directions, keyed on the
        // gateway flag stamped at issuance: a gateway chain is redeemable
        // only by the gateway client, and the gateway client redeems nothing
        // but its gateway chain. The scope clause is defence in depth for a
        // record that carries the reserved scope without the flag (one minted
        // before the scope was reserved). Any mismatch is a chain that should
        // not exist, so it is killed rather than left to be retried.
        $is_gateway_chain  = ! empty($record['gateway']);
        $is_gateway_client = Client_Store::is_protected($client_id);
        $flag_mismatch     = $is_gateway_chain !== $is_gateway_client;
        $scope_mismatch    = ! $is_gateway_client && Refresh_Token_Store::is_gateway_scope((string) $record['scope']);
        if ($flag_mismatch || $scope_mismatch) {
            Refresh_Token_Store::revoke_chain($chain_id);
            return self::deny($client_id);
        }

        // A grant must not outlive the account it was issued for. The
        // access token's own credential fingerprint (Token_Store) already
        // catches a deleted or re-passworded user at validation time; this
        // stops us from cheerfully minting a token for one first.
        if (false === get_userdata($user_id)) {
            Refresh_Token_Store::revoke_chain($chain_id);
            return self::deny($client_id);
        }

        // The audience is carried forward unchanged along the chain.
        $resource = (string) ($record['resource'] ?? Mcp_Resource::canonical());
        if (! Mcp_Resource::matches($resource)) {
            self::audit(false, $client_id);
            return self::invalid_target();
        }

        self::audit(true, $client_id);

        $scope = $is_gateway_chain ? (string) $record['scope'] : Client_Access::refreshed_scope((string) $record['scope'], $requested);

        return self::mint($client_id, $user_id, $scope, $chain_id, $is_gateway_chain, $resource);
    }

    /**
     * Issue an access + refresh token pair on the same grant chain. Both
     * plaintext values exist only in this return array; the stores keep
     * hashes.
     *
     * @return array{access_token: string, token_type: string, expires_in: int, scope: string, refresh_token: string}
     */
    private static function mint(string $client_id, int $user_id, string $scope, string $chain_id, bool $gateway, string $resource): array
    {
        return [
            'access_token'  => Token_Store::issue($client_id, $user_id, $scope, $chain_id, $gateway, $resource),
            'token_type'    => 'Bearer',
            'expires_in'    => Token_Store::TTL_SECONDS,
            'scope'         => $scope,
            'refresh_token' => Refresh_Token_Store::issue($client_id, $user_id, $scope, $chain_id, $gateway, $resource),
        ];
    }

    private static function deny(string $client_id): \WP_Error
    {
        self::audit(false, $client_id);

        return self::invalid_grant();
    }

    private static function invalid_target(): \WP_Error
    {
        return new \WP_Error('invalid_target', 'The requested resource is not served by this authorization server.');
    }

    private static function invalid_grant(): \WP_Error
    {
        return new \WP_Error('invalid_grant', 'The provided authorization grant is invalid, expired, or does not match.');
    }

    private static function audit(bool $allowed, string $client_id, string $ability = 'oauth/token'): void
    {
        try {
            Governance_Audit_Log::record($ability, 'client:' . $client_id, $allowed);
        } catch (\Throwable $e) {
            // Auditing must never break the token exchange outcome it is observing.
        }
    }
}
