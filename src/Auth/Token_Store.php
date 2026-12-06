<?php

namespace WPMCP\Auth;

use WPMCP\Connect\Client_Config_Generator;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Issues and validates OAuth 2.1 bearer access tokens. Backed by a single
 * wpmcp_oauth_tokens option, a map of a SHA-256 hash of the token to its
 * bound record: { client_id, user_id, scope, resource, chain_id, issued_at,
 * pass_fingerprint }. resource is the RFC 8707 audience (Mcp_Resource);
 * Bearer_Auth only honours a token on requests to that resource.
 *
 * Token_Store::validate() is the helper the MCP permission layer
 * (Registrar's execute/permission_callback wiring) calls to authenticate a
 * caller-presented Bearer token to a WP user id and the client's granted
 * scope.
 *
 * Security properties:
 *  - the token is stored hashed, never plaintext (SHA-256, matching
 *    Client_Store/Code_Store: the token is already full-entropy random data
 *    looked up by exact value, not a human secret needing slow hashing), so
 *    a leaked options row cannot be replayed as a bearer token -- an
 *    attacker with read access to the stored hash still cannot present it as
 *    a valid Authorization header, because validate() hashes whatever is
 *    presented and looks up THAT, so presenting the raw hash just looks up
 *    hash(hash(token)), which was never stored;
 *  - tokens expire after TTL_SECONDS; validate() rejects (and evicts) an
 *    expired token. Unlike Code_Store's single-use codes, a valid
 *    unexpired token may be validated repeatedly (that is the point of a
 *    bearer access token);
 *  - tokens are bound to the user's credential state (issue #43 C1/C2): at
 *    issuance, a SHA-256 fingerprint of the user's current password hash
 *    (`user_pass`) is stored alongside the record (never the raw
 *    `user_pass` itself). validate() re-resolves the user via
 *    get_userdata() and rejects if the user no longer exists OR the
 *    fingerprint no longer matches -- so a stolen token stops authenticating
 *    the instant the account is deleted or its password changes, with no
 *    separate revocation store needed. The fingerprint is an internal
 *    bookkeeping field only: it is never included in validate()'s returned
 *    record, never logged, and never surfaced in any endpoint response.
 *
 * Every write is a compare-and-swap through Atomic_Option, as in
 * Code_Store and Refresh_Token_Store: a plain load, modify, save let two
 * requests issuing tokens at the same moment each write back their own copy,
 * and the later write silently dropped the earlier request's token.
 *
 * Revoke, Block and Forget remove a client's rows (revoke_for_client()).
 * The tokens among them that still worked are noted in Cut_Off_Tokens
 * (issue #1349), which refusal_reason() reads so the refusal can say what
 * happened. validate() never reads those notes.
 */
class Token_Store
{
    public const OPTION      = 'wpmcp_oauth_tokens';
    public const TTL_SECONDS = 3600;

    /** What every access token starts with. */
    private const PREFIX = 'at_';

    private static $clock_override = null;

    public static function set_clock_override(?callable $clock): void
    {
        self::$clock_override = $clock;
    }

    private static function now(): int
    {
        return null !== self::$clock_override ? (int) (self::$clock_override)() : time();
    }

    private static function load(): array
    {
        $stored = get_option(self::OPTION, []);
        return is_array($stored) ? $stored : [];
    }

    /**
     * Apply a mutation to the store atomically; see Atomic_Option::mutate().
     * Every write goes through here: requests that issue or revoke tokens at
     * the same moment each re-read the row and retry instead of writing back
     * a stale copy that drops the other's token.
     *
     * @param callable(array<mixed>, bool): array{0: array<mixed>|null, 1: mixed} $mutator
     * @param mixed $on_exhausted Returned when every attempt lost a race.
     */
    private static function mutate(callable $mutator, mixed $on_exhausted = null): mixed
    {
        return Atomic_Option::mutate(self::OPTION, $mutator, $on_exhausted);
    }

    /**
     * Remove every record matching $predicate in one atomic write.
     *
     * @param callable(array<mixed>): bool $predicate
     * @return array<mixed> The removed records, keyed by token hash.
     */
    private static function remove_where(callable $predicate): array
    {
        $removed = self::mutate(
            static function (array $stored) use ($predicate): array {
                $removed = [];
                foreach ($stored as $key => $record) {
                    if ($predicate(is_array($record) ? $record : [])) {
                        $removed[ $key ] = $record;
                        unset($stored[ $key ]);
                    }
                }

                return [[] !== $removed ? $stored : null, $removed];
            },
            []
        );

        return is_array($removed) ? $removed : [];
    }

    /**
     * Whether $record's $field is the string $value.
     *
     * @param array<mixed> $record
     */
    private static function field_is(array $record, string $field, string $value): bool
    {
        return is_string($record[ $field ] ?? null) && $record[ $field ] === $value;
    }

    /**
     * @param string $chain_id Optional refresh-grant chain this token was
     *                          issued along (issue #133). Recording it is
     *                          what lets Refresh_Token_Store's reuse
     *                          detection revoke the access tokens a thief
     *                          already minted, not just the refresh tokens.
     * @param bool   $gateway  Stamp the token as minted from a gateway
     *                          credential chain (issue #142). Token_Grant
     *                          carries it over from the refresh record; it
     *                          is what validate() keys the gateway check on.
     * @param string $resource The audience; defaults to the MCP endpoint.
     * @return string The plaintext bearer token, returned exactly once.
     */
    public static function issue(string $client_id, int $user_id, string $scope, string $chain_id = '', bool $gateway = false, string $resource = ''): string
    {
        $token  = self::PREFIX . bin2hex(random_bytes(32));
        $key    = self::hash($token);
        $record = [
            'client_id'        => $client_id,
            'user_id'          => $user_id,
            'scope'            => $scope,
            'resource'         => '' !== $resource ? $resource : Mcp_Resource::canonical(),
            'chain_id'         => $chain_id,
            'issued_at'        => self::now(),
            'pass_fingerprint' => self::pass_fingerprint($user_id),
            'gateway'          => $gateway,
        ];

        self::mutate(
            static function (array $stored) use ($key, $record): array {
                $stored[ $key ] = $record;
                return [$stored, null];
            }
        );

        return $token;
    }

    /**
     * Validate a presented bearer token. Returns its bound record
     * ({ client_id, user_id, scope, resource }) if the token's hash matches a stored,
     * unexpired record AND the bound user still exists with an unchanged
     * password, otherwise null. An expired match is also evicted.
     */
    public static function validate(string $token): ?array
    {
        $key    = self::hash($token);
        $stored = self::load();

        if (! isset($stored[ $key ])) {
            return null;
        }

        $record = $stored[ $key ];

        if (self::now() > $record['issued_at'] + self::TTL_SECONDS) {
            self::mutate(
                static function (array $stored) use ($key): array {
                    if (! isset($stored[ $key ])) {
                        return [null, null];
                    }
                    unset($stored[ $key ]);
                    return [$stored, null];
                }
            );
            return null;
        }

        $stored_fingerprint  = $record['pass_fingerprint'] ?? null;
        $current_fingerprint = self::pass_fingerprint((int) $record['user_id']);
        if (null === $stored_fingerprint || null === $current_fingerprint) {
            return null;
        }
        if (! hash_equals($stored_fingerprint, $current_fingerprint)) {
            return null;
        }

        // Gateway tokens (issue #142) live and die with the gateway client
        // row. The token store and the clients store are separate options
        // written without a lock, so a refresh that loaded this store before
        // Gateway_Credential::deprovision() swept it can write its freshly
        // minted access token back afterwards. The client row is the one
        // thing that revoke removes and nothing on the grant path recreates,
        // so checking it here keeps the kill switch total. Keyed on the
        // gateway flag stamped at issuance, never on the scope string.
        if (! empty($record['gateway']) && ! Client_Store::is_protected((string) ($record['client_id'] ?? ''))) {
            return null;
        }

        // A revoked or blocked client holds no usable token (issue #1291).
        // Revoke and Block remove the client's tokens, but a refresh that
        // passed client authentication just before can still write a fresh
        // pair afterwards: the token stores are rewritten whole, without a
        // lock. Asking the client's state at use time closes that race
        // whatever the timing.
        $client_id = is_array($record) && is_string($record['client_id'] ?? null) ? $record['client_id'] : '';
        if (self::client_cut_off($client_id)) {
            return null;
        }

        return [
            'client_id' => $record['client_id'],
            'user_id'   => $record['user_id'],
            'scope'     => $record['scope'],
            // Tokens issued before audience binding carry no resource; they
            // were only ever minted for the MCP endpoint.
            'resource'  => (string) ($record['resource'] ?? Mcp_Resource::canonical()),
        ];
    }

    /**
     * Whether a client may no longer use any token it holds (issue #1291):
     * it was revoked (its registration is gone, or its metadata document
     * entry was forgotten) or blocked (its entry is denied, or the site
     * requires approval and it is not approved). The rule the token
     * endpoint applies when the client authenticates, minus the secret, so
     * a token is honoured only while its client could still get one.
     * Switching metadata document clients off is left to the token
     * endpoint, as before.
     */
    public static function client_cut_off(string $client_id): bool
    {
        return null !== self::cut_off_reason($client_id);
    }

    /**
     * Why a client may no longer use its tokens, or null when it may:
     * 'revoked' (Revoke or Forget, or a client the site no longer knows),
     * 'blocked' (Block) or 'pending' (the site requires approval and the
     * client is not approved yet). cut_off_message() words each for the
     * person using the AI app.
     */
    public static function cut_off_reason(string $client_id): ?string
    {
        if ('' === $client_id) {
            return 'revoked';
        }
        if (null !== Client_Store::get($client_id) || (Client_Metadata_Document::looks_like_url($client_id) && Client_Metadata_Document::admits($client_id))) {
            return null;
        }
        if (! Client_Metadata_Document::looks_like_url($client_id)) {
            return 'revoked';
        }

        return match (Client_Metadata_Document::status($client_id)) {
            ''       => 'revoked',
            'denied' => 'blocked',
            default  => 'pending',
        };
    }

    /**
     * The cut_off_reason() of the client a presented access token is bound
     * to, or null when the token is unknown or its client may use it.
     * Bearer_Auth turns it into an invalid_token answer that says what to do.
     *
     * The token is known while its row is stored (one a refresh minted
     * while Revoke or Block was clicked, issue #1291), and after the click
     * removed the row, for as long as the token would have worked (issue
     * #1349, Cut_Off_Tokens). Either way the reason is the client's state
     * now, so an app that was unblocked, or signed in again after Forget,
     * gets no stale explanation for a dead token. Called only for a token
     * validate() already refused.
     */
    public static function refusal_reason(string $token): ?string
    {
        $key    = self::hash($token);
        $record = self::load()[ $key ] ?? null;
        if (! is_array($record)) {
            // Looked up only for a value shaped like our tokens, so any
            // other refused bearer value costs no read.
            $cut_off = str_starts_with($token, self::PREFIX) ? Cut_Off_Tokens::client_of(Cut_Off_Tokens::ACCESS, $key, self::now()) : null;

            return null === $cut_off ? null : self::cut_off_reason($cut_off);
        }

        $client_id = $record['client_id'] ?? null;

        return is_string($client_id) ? self::cut_off_reason($client_id) : null;
    }

    /**
     * Where the person fixes a cut-off connection, built from this site
     * (issue #1291): the Connection screen in this site's wp-admin (the
     * current site's on a network), and the MCP endpoint address the
     * Connection screen shows. Both come from Client_Config_Generator, not
     * from the admin page class, so a refusal never loads wp-admin code.
     *
     * @return array{connection_url: string, mcp_url: string}
     */
    public static function cut_off_links(): array
    {
        return [
            'connection_url' => Client_Config_Generator::connection_url(),
            'mcp_url'        => Client_Config_Generator::endpoint(),
        ];
    }

    /**
     * What the person using the AI app reads when its client is cut off
     * (issue #1291): what happened on which site, and exactly where to fix
     * it, with the links from cut_off_links().
     */
    public static function cut_off_message(string $reason): string
    {
        $links = self::cut_off_links();
        $home  = untrailingslashit(home_url());
        $name  = trim(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));

        return match ($reason) {
            'blocked' => sprintf('A site administrator blocked this app on %1$s. They can unblock it here: %2$s.', '' === $name ? $home : $name, $links['connection_url']),
            'pending' => sprintf('A site administrator has to approve this app first, here: %s.', $links['connection_url']),
            default   => sprintf(
                'This connection was removed on %1$s. In your AI app, remove the WPMCP server and add it again with this address: %2$s. A site admin approves it here: %3$s.',
                '' === $name ? $home : sprintf('%s (%s)', $name, $home),
                $links['mcp_url'],
                $links['connection_url']
            ),
        };
    }

    /**
     * Revoke every access token issued along a refresh-grant chain
     * (issue #133). Called by Refresh_Token_Store when it detects a
     * rotated token being reused past its grace window: revoking only the
     * refresh chain would leave the thief holding a working access token
     * for up to TTL_SECONDS.
     *
     * @return int Number of tokens removed.
     */
    public static function revoke_chain(string $chain_id): int
    {
        if ('' === $chain_id) {
            return 0;
        }

        return count(self::remove_where(static fn(array $record): bool => self::field_is($record, 'chain_id', $chain_id)));
    }

    /**
     * Revoke one access token, only when it is bound to $client_id (RFC 7009
     * revocation by the client it was issued to, wpmcp-pro#230).
     *
     * @return bool Whether a token was removed.
     */
    public static function revoke_token(string $token, string $client_id): bool
    {
        $key = self::hash($token);

        return true === self::mutate(
            static function (array $stored) use ($key, $client_id): array {
                $record = $stored[ $key ] ?? null;
                if (! is_array($record) || ($record['client_id'] ?? null) !== $client_id) {
                    return [null, false];
                }
                unset($stored[ $key ]);
                return [$stored, true];
            },
            false
        );
    }

    /**
     * Revoke every access token bound to a client. Returns the number
     * removed. The ones that still worked are then noted in Cut_Off_Tokens
     * (issue #1349), so the app's next call can be told what happened;
     * the rows themselves are gone either way.
     */
    public static function revoke_for_client(string $client_id): int
    {
        $cut_off = self::remove_where(static fn(array $record): bool => self::field_is($record, 'client_id', $client_id));

        if ([] !== $cut_off) {
            Cut_Off_Tokens::remember(Cut_Off_Tokens::ACCESS, $client_id, $cut_off, self::TTL_SECONDS, self::now());
        }

        return count($cut_off);
    }

    /** Whether any access token is currently bound to a client. */
    public static function has_tokens_for_client(string $client_id): bool
    {
        foreach (self::load() as $record) {
            if ((string) ($record['client_id'] ?? '') === $client_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sweep expired access tokens (issue #133). Until now eviction was
     * lazy and on-touch only: an expired token was removed the next time
     * someone happened to present it, so tokens from clients that simply
     * went away accumulated in the option forever. Idempotent.
     *
     * @return int Number of tokens removed.
     */
    public static function gc(): int
    {
        $now = self::now();

        return count(self::remove_where(static fn(array $record): bool => $now > (is_numeric($record['issued_at'] ?? null) ? (int) $record['issued_at'] : 0) + self::TTL_SECONDS));
    }

    /**
     * A SHA-256 fingerprint of the user's current password hash, or null if
     * the user no longer exists. Public since issue #142 so
     * Refresh_Token_Store can bind long-lived gateway refresh tokens to the
     * same credential state, using one definition of "fingerprint" rather
     * than two that could drift apart. Never the raw user_pass itself; used only
     * to detect "this user still exists and their credentials have not
     * changed since token issuance" (issue #43 C1/C2). Never returned from
     * validate(), never logged. Public so Refresh_Token_Store binds refresh
     * records to the same credential state.
     */
    public static function pass_fingerprint(int $user_id): ?string
    {
        $user = get_userdata($user_id);
        if (false === $user) {
            return null;
        }

        return hash('sha256', $user->user_pass);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
