<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether a logged email holds a password, a code or a link that works once
 * (password reset, magic login, email change, account activation), so that
 * it must not be sent again (issue #1484).
 *
 * It starts from the redaction the log reads use (Email_Log_Pack::
 * redact_links()): anything they would hide stops a resend. A wrong "no" here
 * sends a working login link, so it also looks where a read does not: at links
 * without http (relative, app links), inside tracking links that carry the
 * real address URL-encoded, at the text with its HTML tags removed, and at
 * parameter names used by login and email change links. When a pattern
 * cannot run, the answer is yes. It is still pattern matching: it cannot
 * recognise every secret.
 */
final class Email_Secret_Scan
{
    /** Names of link parameters that carry a secret. */
    private const PARAMETER = '/token|magic|passw|auto_?login|one_?time|newuseremail|adminhash|(^|[_\-])(key|hash|nonce|otp|code|pass|pwd|secret|sig|signature|auth|jwt|login|reset|verify|invite|activation|confirm)$/i';

    private const PATTERNS = [
        // A page that resets a password, activates an account or logs in by link, with or without http.
        '~/[^\s"\'<>]*(wp-login\.php|wp-activate\.php|lost-?password|reset-?pass|password-?reset|set-?password|magic-?(link|login)|one-?time-?(link|login)|passwordless|auto-?login)~i',
        // A signed token (JWT).
        '/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/',
        // "482913 is your login code".
        '/\b[0-9]{4,8}\s+is\s+(your|the)\b[^.]{0,40}\b(code|pin|otp|passcode|password)\b/i',
        // "Enter this code to sign in: 482 913".
        '/\b(code|pin|otp|passcode)\b[^.:]{0,60}[:\n]\s*[0-9][0-9 \-]{2,10}[0-9]\b/i',
    ];

    private function __construct()
    {
    }

    public static function found(string $text): bool
    {
        foreach (self::variants($text) as $variant) {
            if (null === $variant || Email_Log_Pack::redact_links($variant) !== $variant || self::secret_parameter($variant)) {
                return true;
            }
            foreach (self::PATTERNS as $pattern) {
                if (0 !== preg_match($pattern, $variant)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The text as stored, with HTML entities decoded, with one and two levels
     * of URL encoding decoded, each with every link turned into an http one, and
     * without its tags. Null for a form that could not be made.
     *
     * @return list<string|null>
     */
    private static function variants(string $text): array
    {
        $plain = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $once  = rawurldecode($plain);
        $forms = [ $text ];
        foreach (array_unique([ $plain, $once, rawurldecode($once) ]) as $form) {
            $forms[] = preg_replace(
                [ '~\b[a-z][a-z0-9+.\-]*://~i', '~(href\s*=\s*["\']?)/+~i' ],
                [ 'https://', '$1https://site.invalid/' ],
                $form
            );
        }
        $untagged = preg_replace([ '~<(style|script)\b.*?</\1\s*>~is', '/<[a-z\/!][^>]*>/i' ], ' ', $text);
        $forms[]  = null === $untagged ? null : html_entity_decode($untagged, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $forms;
    }

    private static function secret_parameter(string $text): bool
    {
        if (false === preg_match_all('/[?&;#]([a-z0-9_\-\[\]]+)=[^&\s"\'<>#]/i', $text, $found)) {
            return true;
        }
        foreach ($found[1] as $name) {
            if (0 !== preg_match(self::PARAMETER, $name)) {
                return true;
            }
        }
        return false;
    }
}
