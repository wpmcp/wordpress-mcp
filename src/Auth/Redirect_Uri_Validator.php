<?php

namespace WPMCP\Auth;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Validates a redirect_uri submitted to Dynamic Client Registration (RFC
 * 7591) against OAuth 2.1's rules: the URI must be absolute, must not carry a
 * fragment (RFC 6749 3.1.2), and plain 'http' is only acceptable for a
 * loopback host (127.0.0.1, ::1, or localhost) so native/CLI clients using an
 * ephemeral local redirect still work; every other scheme+host combination
 * must be 'https', or a native app's private-use scheme.
 *
 * Private-use schemes (wpmcp-pro#230): RFC 8252 section 7.1 has a native app
 * use a scheme in reverse domain name form, such as com.example.app, so
 * those (any scheme with a dot) are accepted. A scheme without a dot is
 * accepted only when it is a known native MCP client's (NATIVE_SCHEMES:
 * Cursor's cursor:, VS Code's vscode: and vscode-insiders:) or a site adds
 * it with the wpmcp_oauth_redirect_uri_schemes filter. Anything else, such
 * as file:, ftp: or ws:, is refused, and no filter can allow javascript:,
 * data: or vbscript:.
 *
 * It also decides whether the redirect_uri of an authorization request is
 * one the client registered (matches_registered(), issue #1351): an exact
 * match, or the same loopback address on another port.
 */
class Redirect_Uri_Validator
{
    private const LOOPBACK_HOSTS = ['127.0.0.1', '::1', 'localhost'];

    /**
     * A loopback redirect written plainly, and nothing else: the scheme
     * http, one of the three loopback hosts (the ones in LOOPBACK_HOSTS,
     * with ::1 in its brackets), an optional decimal port without a leading
     * zero, then nothing, or a path or query free of backslashes, '#',
     * spaces and control bytes. Group 1 is the host, 2 the port, 3 the rest.
     *
     * The whole string is matched as written (D: no trailing newline) and
     * nothing is parsed. PHP's URL parser is lenient where a browser is not:
     * it reads "http://other.example\@127.0.0.1:8765/" as host 127.0.0.1,
     * which a browser opens on other.example, and it reads the ports
     * "8765x", "+8765" and "08765" as 8765. Here the authority can hold a
     * loopback host and a port and nothing more, so no userinfo, backslash
     * or lookalike host gets through.
     */
    private const LOOPBACK_REDIRECT = '~^http://(127\.0\.0\.1|\[::1\]|localhost)(?::([1-9][0-9]{0,4}))?((?:[/?][^\x00-\x20\x7f\\\\#]*)?)$~D';

    /**
     * Schemes that are never acceptable as a redirect_uri regardless of
     * absoluteness, because they execute in a context the OAuth redirect
     * response does not control (e.g. a browser evaluating 'javascript:' as
     * script rather than navigating). Defense in depth: this check is not
     * the app's only protection against such schemes, but DCR must not be
     * the place a malicious client smuggles one in as a "custom app scheme".
     */
    private const DENYLISTED_SCHEMES = ['javascript', 'data', 'vbscript'];

    /** Dot-less private-use schemes of native MCP clients that register them (see the class docblock). */
    private const NATIVE_SCHEMES = ['cursor', 'vscode', 'vscode-insiders'];

    public static function is_valid(string $uri): bool
    {
        if ('' === $uri) {
            return false;
        }

        $parts = wp_parse_url($uri);
        if (false === $parts) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ('' === $scheme) {
            return false;
        }

        if (isset($parts['fragment'])) {
            return false;
        }

        if (in_array($scheme, self::DENYLISTED_SCHEMES, true)) {
            return false;
        }

        if ('http' === $scheme) {
            $host = strtolower(trim($parts['host'] ?? '', '[]'));
            return in_array($host, self::LOOPBACK_HOSTS, true);
        }

        if ('https' === $scheme) {
            return isset($parts['host']) && '' !== $parts['host'];
        }

        // A native app's private-use scheme: reverse domain name form, or a
        // known client's (see the class docblock).
        if (str_contains($scheme, '.')) {
            return true;
        }

        return in_array($scheme, self::native_schemes(), true);
    }

    /**
     * The dot-less private-use schemes accepted, after the
     * wpmcp_oauth_redirect_uri_schemes filter.
     *
     * @return string[]
     */
    private static function native_schemes(): array
    {
        /**
         * Filters the private-use redirect URI schemes accepted at client
         * registration in addition to https, loopback http and reverse
         * domain name schemes (com.example.app). Add the scheme of a native
         * MCP client that registers one, such as 'myapp' for myapp://...
         *
         * @param mixed $schemes A list of lower-case scheme names, without ':'.
         */
        $schemes = apply_filters('wpmcp_oauth_redirect_uri_schemes', self::NATIVE_SCHEMES);

        return array_values(array_map('strtolower', array_filter((array) $schemes, 'is_string')));
    }

    /**
     * Whether $requested, the redirect_uri of an authorization request, is
     * one of the client's $registered redirect URIs (issue #1351).
     *
     * An exact match always is. Beyond that there is one exception, for
     * native apps: an app listens on a free port of the user's own machine
     * and cannot know it when it registers, so RFC 8252 section 7.3 has the
     * authorization server "allow any port to be specified at the time of
     * the request for loopback IP redirect URIs", and section 8.4 requires
     * an exact match "except for the port URI component". So $requested
     * also matches a registered URI when both are plain loopback redirects
     * (LOOPBACK_REDIRECT) and are the same string once the port is taken
     * out: the port may be added, changed or left out, and nothing else.
     *
     * The hostname localhost gets the same treatment as the two IP
     * literals. RFC 8252 section 8.3 advises apps against it but does not
     * tell servers to refuse it, OAuth 2.1 (draft 13, section 4.1.1) names
     * "a localhost URI" for this very exception, and it is what apps send
     * in practice. The three hosts are not interchangeable: each must be
     * registered itself.
     *
     * The caller redirects to $requested, the address the app asked for, so
     * the rule must never accept a string a browser would open anywhere but
     * that same loopback host; see LOOPBACK_REDIRECT. A spelling the
     * pattern does not know (upper case, https, a custom scheme, another
     * form of the address) is not a loopback redirect here and needs an
     * exact match, so the pattern fails closed.
     *
     * @param array<mixed> $registered The client's redirect_uris; an entry
     *                                 that is not a string matches nothing.
     */
    public static function matches_registered(string $requested, array $registered): bool
    {
        if (in_array($requested, $registered, true)) {
            return true;
        }

        $wanted = self::without_loopback_port($requested);
        if (null === $wanted) {
            return false;
        }

        foreach ($registered as $uri) {
            if (is_string($uri) && self::without_loopback_port($uri) === $wanted) {
                return true;
            }
        }

        return false;
    }

    /** $uri with its port taken out when it is a plain loopback redirect (LOOPBACK_REDIRECT), else null. */
    private static function without_loopback_port(string $uri): ?string
    {
        if (1 !== preg_match(self::LOOPBACK_REDIRECT, $uri, $parts)) {
            return null;
        }

        if ('' !== $parts[2] && (int) $parts[2] > 65535) {
            return null;
        }

        return 'http://' . $parts[1] . $parts[3];
    }
}
