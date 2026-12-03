<?php

declare(strict_types=1);

namespace WPMCP\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Remembers which tokens Revoke, Block and Forget cut off (issue #1349), so
 * the site can still tell the person using the app what happened.
 *
 * Those three buttons delete the client's rows from the token stores, and a
 * deleted row is all the 2.0.3 explanation (issue #1291) was built from: the
 * app's next call was indistinguishable from a made-up token and got the
 * plain 401. When the rows go, this keeps one note per token that could
 * still have been used, in the wpmcp_oauth_cut_off_tokens option:
 *
 *     sha256("wpmcp-cut-off:<kind>:<the token store's key>")
 *         => { client_id, expires_at }
 *
 * A note says "this token belonged to that client and would have worked
 * until then" and nothing else. What it is, and is not:
 *
 *  - Not a credential. Nothing that authenticates reads this option:
 *    Token_Store::validate() and Refresh_Token_Store::redeem() know only
 *    their own stores, where the row is gone for good. A note holds no
 *    token, no user, no scope and no secret, and its key is not a key of
 *    either token store, so nothing copied out of here opens anything.
 *  - Read only after a token was already refused, and only to choose the
 *    wording of that refusal. The reason itself comes from the client's
 *    state at that moment (Token_Store::cut_off_reason()), so an app that
 *    was unblocked, or forgotten and then signed in again, gets the plain
 *    answer for its old tokens and not a stale one.
 *  - No oracle. A note is found only by the exact token that was cut off
 *    (256 random bits), and at the token endpoint only together with the
 *    client_id it belonged to. Every other value gets the answer it got
 *    before. An access note never answers for a refresh token, nor the
 *    other way round. Reading never writes.
 *  - Bounded. A note ends when its token would have stopped working (an
 *    hour for an access token, the refresh lifetime for a refresh token)
 *    and never later than MAX_AGE after the click. At most MAX_ENTRIES are
 *    kept; beyond that the ones that end soonest go first, so the hour-long
 *    access notes of an app that minted hundreds of tokens cannot push out
 *    another app's refresh note. Tokens that could no longer be used when
 *    the click came (expired, or a refresh token already rotated) and the
 *    gateway credential's tokens are never remembered.
 *
 * The option is created on the first click that has something to remember,
 * is not autoloaded, and is written by compare-and-swap (Atomic_Option), so
 * two clicks cannot lose each other's notes. Each site of a network keeps
 * its own.
 */
final class Cut_Off_Tokens
{
    public const OPTION = 'wpmcp_oauth_cut_off_tokens';

    public const ACCESS  = 'access';
    public const REFRESH = 'refresh';

    /** The most notes a site keeps. */
    public const MAX_ENTRIES = 200;

    /** The longest a note is kept after the click, whatever the token's lifetime: 30 days. */
    public const MAX_AGE = 2592000;

    /**
     * Remember the tokens among $records that could still have been used:
     * the rows a click just removed from a token store.
     *
     * Never throws, and runs after the rows are gone: cutting the client
     * off must not depend on this bookkeeping.
     *
     * @param string       $kind    self::ACCESS or self::REFRESH.
     * @param array<mixed> $records The removed rows, by the store's own key.
     * @param int          $ttl     How long that store honours a token after it was issued.
     */
    public static function remember(string $kind, string $client_id, array $records, int $ttl, int $now): void
    {
        $notes = [];
        foreach ($records as $store_key => $record) {
            $expires_at = self::usable_until($record, $ttl);
            if (null === $expires_at || $now > $expires_at) {
                continue;
            }
            $notes[ self::key($kind, (string) $store_key) ] = [
                'client_id'  => $client_id,
                'expires_at' => min($expires_at, $now + self::MAX_AGE),
            ];
        }

        if ([] === $notes) {
            return;
        }

        try {
            Atomic_Option::mutate(
                self::OPTION,
                static fn (array $stored): array => [self::capped(self::live($stored, $now) + $notes), null]
            );
        } catch (\Throwable) {
            // The client is already cut off. Without the note its old tokens
            // get the plain refusal, as they did before this class existed.
        }
    }

    /**
     * The client a cut-off token belonged to, or null when the token is not
     * remembered (any longer). One read, never a write.
     *
     * @param string $kind      self::ACCESS or self::REFRESH.
     * @param string $store_key The key the token store had the token under.
     */
    public static function client_of(string $kind, string $store_key, int $now): ?string
    {
        $stored = get_option(self::OPTION, []);
        if (! is_array($stored)) {
            return null;
        }

        $note = self::note($stored[ self::key($kind, $store_key) ] ?? null, $now);

        return null === $note ? null : $note['client_id'];
    }

    /**
     * Drop the notes that have ended. Part of the OAuth sweep (Oauth_Gc).
     *
     * @return int Number of notes removed.
     */
    public static function gc(?int $now = null): int
    {
        $now    = $now ?? time();
        $stored = get_option(self::OPTION, []);
        if (! is_array($stored) || [] === $stored) {
            return 0;
        }

        $removed = Atomic_Option::mutate(
            self::OPTION,
            static function (array $stored) use ($now): array {
                $live = self::live($stored, $now);

                return [$live, count($stored) - count($live)];
            },
            0
        );

        return is_int($removed) ? $removed : 0;
    }

    /**
     * Until when a removed row could still have been used, or null when it
     * could not, or must not be remembered: a refresh token that was
     * already rotated (the app holds its successor), a gateway credential's
     * token (a server-side proxy with its own screen, not an AI app a person
     * removes and adds again), or a row that is not a token record.
     */
    private static function usable_until(mixed $record, int $ttl): ?int
    {
        if (! is_array($record) || false !== ($record['gateway'] ?? false) || 0 !== ($record['rotated_at'] ?? 0)) {
            return null;
        }

        $issued_at = $record['issued_at'] ?? null;

        return is_int($issued_at) ? $issued_at + $ttl : null;
    }

    /**
     * A stored value as a note, or null when it is not one or has ended.
     *
     * @return array{client_id: string, expires_at: int}|null
     */
    private static function note(mixed $stored, int $now): ?array
    {
        if (! is_array($stored)) {
            return null;
        }

        $client_id  = $stored['client_id'] ?? null;
        $expires_at = $stored['expires_at'] ?? null;
        if (! is_string($client_id) || ! is_int($expires_at) || $now > $expires_at) {
            return null;
        }

        return ['client_id' => $client_id, 'expires_at' => $expires_at];
    }

    /**
     * The notes in $stored that have not ended, in the order they were
     * remembered. Anything that is not a note is dropped.
     *
     * @param array<mixed> $stored
     * @return array<string, array{client_id: string, expires_at: int}>
     */
    private static function live(array $stored, int $now): array
    {
        $live = [];
        foreach ($stored as $key => $value) {
            $note = self::note($value, $now);
            if (null !== $note) {
                $live[ (string) $key ] = $note;
            }
        }

        return $live;
    }

    /**
     * At most MAX_ENTRIES of $notes: the ones that end soonest are dropped
     * first, and among those that end together, the ones remembered first.
     *
     * @param array<string, array{client_id: string, expires_at: int}> $notes
     * @return array<string, array{client_id: string, expires_at: int}>
     */
    private static function capped(array $notes): array
    {
        if (count($notes) <= self::MAX_ENTRIES) {
            return $notes;
        }

        uasort($notes, static fn (array $a, array $b): int => $a['expires_at'] <=> $b['expires_at']);

        return array_slice($notes, -self::MAX_ENTRIES, null, true);
    }

    /**
     * Where a token's note is kept: a hash of the kind and the token store's
     * key, so this option never holds a key of either token store.
     */
    private static function key(string $kind, string $store_key): string
    {
        return hash('sha256', 'wpmcp-cut-off:' . $kind . ':' . $store_key);
    }
}
