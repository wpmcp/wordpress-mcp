<?php

declare(strict_types=1);

namespace WPMCP\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * OAuth 2.0 Token Revocation (RFC 7009) for the revocation endpoint
 * (POST /wp-json/wpmcp/v1/oauth/revoke, wpmcp-pro#230), so a client can end
 * its own session, for example on sign-out, without an administrator.
 *
 * - The client authenticates exactly as at the token endpoint
 *   (Token_Grant::authenticate_client()); a failure is invalid_client and
 *   nothing is revoked.
 * - The token is looked up as an access token and as a refresh token,
 *   whatever token_type_hint says (section 2.1 lets the server extend its
 *   search past the hint, and a wrong hint must not keep a token alive).
 * - An access token is removed on its own. A refresh token ends its whole
 *   grant: every refresh token and access token of its chain
 *   (Refresh_Token_Store::revoke_chain()), as section 2.1 recommends.
 * - Only the caller's own tokens are revoked. An unknown token, or one
 *   issued to another client, is answered with the same 200 and left as it
 *   is (section 2.2), so the endpoint tells nobody whether a token exists.
 */
final class Token_Revocation
{
    /**
     * @param array<mixed> $params Decoded revocation request body.
     * @return true|\WP_Error true for every request answered 200.
     */
    public static function revoke(array $params): bool|\WP_Error
    {
        $client_id = Token_Grant::authenticate_client($params);
        if (is_wp_error($client_id)) {
            return $client_id;
        }

        $token = is_string($params['token'] ?? null) ? $params['token'] : '';
        if ('' === $token) {
            return new \WP_Error('invalid_request', 'The token parameter is required.');
        }

        if (! Token_Store::revoke_token($token, $client_id)) {
            $chain = Refresh_Token_Store::chain_of($token, $client_id);
            if (null !== $chain) {
                Refresh_Token_Store::revoke_chain($chain);
            }
        }

        return true;
    }
}
