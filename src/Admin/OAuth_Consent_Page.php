<?php

namespace WPMCP\Admin;

use WPMCP\Auth\Authorization_Grant;
use WPMCP\Auth\Client_Access;
use WPMCP\Auth\Client_Metadata_Document;
use WPMCP\Auth\Client_Store;
use WPMCP\Auth\OAuth_Config;
use WPMCP\Identity\Identity_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The OAuth consent screen (issue #454).
 *
 * An MCP client sends the user's browser to the authorization endpoint,
 * which redirects here (Endpoints::authorize_redirect()). This is an
 * admin-post.php action, so WordPress handles signing in: a signed-out
 * browser is sent to the login screen and comes back. The screen names the
 * client and where it will send the user back to, and asks for an access
 * level:
 *
 *  - Full access: the client can do what this user can do (scope `mcp`);
 *  - Read-only: it can list and read, and every other ability is refused
 *    (scope `mcp:read`). A client that asked only for `mcp:read` is offered
 *    nothing else;
 *  - a scoped identity (site owners only): the client is limited exactly as
 *    that identity is, including its allowed IPs.
 *
 * When a site owner already set a narrower level on this user's
 * connection to the client, the screen says that level stays (issue #505)
 * and does not offer full access over a read-only restriction.
 *
 * Nothing is shown and nothing redirects until Authorization_Grant::validate()
 * accepts the request, so the screen never names an unknown client and never
 * sends the browser to a redirect_uri the client did not register (a
 * loopback address may be on another port than the registered one, since a
 * native app listens on a free port, issue #1351). The
 * decision is a nonce-checked POST; allowing issues the code through
 * Authorization_Grant::authorize(), which records the choice in
 * Client_Access, and the browser goes back with `code` and `state`. Denying
 * sends it back with `error=access_denied`. Framing is refused, so the
 * buttons cannot be clickjacked.
 */
class OAuth_Consent_Page
{
    public const ACTION       = 'wpmcp_oauth_authorize';
    public const NONCE_ACTION = 'wpmcp_oauth_consent';

    /** A client first seen less than this long ago gets a warning. */
    private const RECENT_CLIENT_SECONDS = 900;

    /** The authorization request parameters carried through the screen. */
    private const PARAMS = ['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'scope', 'state', 'resource'];

    public static function register(): void
    {
        add_action('admin_post_' . self::ACTION, [new self(), 'handle']);
        add_action('admin_post_nopriv_' . self::ACTION, [self::class, 'require_login']);
    }

    /** The consent screen URL for an authorization request. */
    public static function url(array $params): string
    {
        // The request goes on as the client sent it; the screen checks each
        // value when it reads it (pick()).
        $args = ['action' => self::ACTION];
        foreach (self::PARAMS as $key) {
            if (isset($params[ $key ]) && is_string($params[ $key ])) {
                $args[ $key ] = $params[ $key ];
            }
        }

        return add_query_arg(array_map('rawurlencode', $args), admin_url('admin-post.php'));
    }

    /** admin_post_nopriv: send a signed-out browser to log in and back. */
    public static function require_login(): void
    {
        auth_redirect();
    }

    /** admin_post: show the screen (GET) or act on the decision (POST). */
    public function handle(): void
    {
        nocache_headers();
        send_frame_options_header();

        if (! OAuth_Config::is_enabled()) {
            wp_die(esc_html__('OAuth is not enabled on this site.', 'wpmcp'), '', ['response' => 404]);
        }

        // The approval is scoped to this account, so it needs an account
        // that belongs to this site.
        if (! current_user_can('read')) {
            wp_die(esc_html__('Your account cannot approve connections on this site.', 'wpmcp'), '', ['response' => 403]);
        }

        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if ('POST' === $method) {
            $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
            if (false === wp_verify_nonce($nonce, self::NONCE_ACTION)) {
                wp_die(esc_html__('Security check failed. Go back to the application and connect again.', 'wpmcp'), esc_html__('Authorization failed', 'wpmcp'), ['response' => 403]);
            }

            $posted = ['_wpnonce' => $nonce];
            foreach (array_merge(self::PARAMS, ['decision', 'access']) as $key) {
                if (isset($_POST[ $key ]) && is_string($_POST[ $key ])) {
                    if (in_array($key, self::EXACT, true)) {
                        // A registered value is kept only as sent (see clean()).
                        $value          = filter_var(wp_unslash($_POST[ $key ]), FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => self::EXACT_PATTERN]]);
                        $posted[ $key ] = is_string($value) ? self::clean($key, $value) : '';
                    } else {
                        $posted[ $key ] = sanitize_text_field(wp_unslash($_POST[ $key ]));
                    }
                }
            }

            $location = $this->decide($posted);
            if (is_wp_error($location)) {
                wp_die(esc_html($location->get_error_message()), esc_html__('Authorization failed', 'wpmcp'), ['response' => 400]);
            }
            // The client's own registered redirect_uri (a loopback one on
            // the port the app asked for, issue #1351), checked by
            // Authorization_Grant::validate(); it is on another host by design.
            wp_redirect($location); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
            exit;
        }

        // Showing the screen changes nothing; the decision it posts is
        // nonce-checked above.
        $params = [];
        foreach (self::PARAMS as $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the authorization request.
            if (isset($_GET[ $key ]) && is_string($_GET[ $key ])) {
                if (in_array($key, self::EXACT, true)) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the authorization request.
                    $value          = filter_var(wp_unslash($_GET[ $key ]), FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => self::EXACT_PATTERN]]);
                    $params[ $key ] = is_string($value) ? self::clean($key, $value) : '';
                } else {
                    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of the authorization request.
                    $params[ $key ] = sanitize_text_field(wp_unslash($_GET[ $key ]));
                }
            }
        }

        echo $this->render($params); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes every value.
        exit;
    }

    /**
     * Act on a posted decision. Returns where to send the browser: the
     * client's redirect_uri with a code or access_denied. A WP_Error when
     * the nonce or the request is not valid, in which case the browser is
     * not sent anywhere.
     */
    public function decide(array $post): string|\WP_Error
    {
        if (false === wp_verify_nonce(sanitize_text_field(self::str($post['_wpnonce'] ?? '')), self::NONCE_ACTION)) {
            return new \WP_Error('invalid_nonce', __('Security check failed. Go back to the application and connect again.', 'wpmcp'));
        }

        $params  = self::pick($post);
        $request = Authorization_Grant::validate($params);
        if (is_wp_error($request)) {
            return $request;
        }

        $back = ['state' => $params['state'] ?? ''];
        if ('allow' !== sanitize_key(self::str($post['decision'] ?? ''))) {
            return self::back($request['redirect_uri'], ['error' => 'access_denied'] + $back);
        }

        $grant = Authorization_Grant::authorize($params + ['access' => sanitize_text_field(self::str($post['access'] ?? ''))]);
        if (is_wp_error($grant)) {
            return $grant;
        }

        return self::back($request['redirect_uri'], ['code' => $grant['code']] + $back);
    }

    /** The screen's HTML for an authorization request. */
    public function render(array $params): string
    {
        $params  = self::pick($params);
        $request = Authorization_Grant::validate($params);
        $title   = __('Connect an application', 'wpmcp');

        if (is_wp_error($request)) {
            $body = '<h1>' . esc_html__('This connection request cannot be accepted', 'wpmcp') . '</h1>'
                . '<p>' . esc_html($request->get_error_message()) . '</p>'
                . '<p>' . esc_html__('Go back to the application and try connecting again.', 'wpmcp') . '</p>';

            return self::document($title, $body);
        }

        $user      = wp_get_current_user();
        $name      = '' !== $request['client_name'] ? $request['client_name'] : __('An application', 'wpmcp');
        $host      = (string) wp_parse_url($request['redirect_uri'], PHP_URL_HOST);
        // A client in the store registered itself (DCR) and chose its own
        // name; any other client here was read from a metadata document.
        $registered = Client_Store::get($request['client_id']);
        $since      = null !== $registered
            ? ($registered['created_at'] ?? 0)
            : (Client_Metadata_Document::clients()[ $request['client_id'] ]['first_seen'] ?? 0);
        $since      = is_numeric($since) ? (int) $since : 0;
        $read_only = Client_Access::is_read_only_scope($request['scope']);

        // Issue #505: a level a site owner set on this user's connection to
        // the client is kept whatever is chosen here, so say so, and do not
        // offer full access when it cannot be honored.
        $restriction = Client_Access::owner_restriction($request['client_id'], (int) $user->ID);
        $notice      = '';
        if (null !== $restriction && Client_Access::IDENTITY === $restriction['level']) {
            $notice = sprintf(
                /* translators: %s: scoped identity name. */
                __('A site owner has limited this application to the "%s" identity for your account. It stays limited that way whatever you choose here; choosing read only narrows it further.', 'wpmcp'),
                (string) $restriction['identity']
            );
        } elseif (null !== $restriction) {
            $read_only = true;
            $notice    = __('A site owner has limited this application to read-only access for your account, so full access cannot be chosen here. Ask a site owner if it needs more.', 'wpmcp');
        }

        $options = [];
        if (! $read_only) {
            $options[ Client_Access::FULL ] = [__('Full access', 'wpmcp'), __('It can do anything your account can do on this site, including changing content and settings.', 'wpmcp')];
        }
        $options[ Client_Access::READ ] = [__('Read only', 'wpmcp'), __('It can look things up and read content. Anything that would change the site is refused.', 'wpmcp')];
        if (current_user_can('manage_options')) {
            foreach (Identity_Store::list() as $identity) {
                $identity_name = (string) ($identity['name'] ?? '');
                if ('' === $identity_name) {
                    continue;
                }
                $options[ 'identity:' . $identity_name ] = [
                    /* translators: %s: scoped identity name. */
                    sprintf(__('As the "%s" identity', 'wpmcp'), $identity_name),
                    __('Limited to what this scoped identity allows, including its allowed IP addresses.', 'wpmcp'),
                ];
            }
        }

        $body  = '<h1>' . esc_html(sprintf(/* translators: %s: application name. */ __('%s wants to connect to this site', 'wpmcp'), $name)) . '</h1>';
        if (null !== $registered) {
            $body .= '<p class="note">' . esc_html__('(name chosen by the app, not verified)', 'wpmcp') . '</p>';
        } else {
            $body .= '<p class="note">' . sprintf(
                /* translators: %s: host the client metadata document is published at. */
                esc_html__('published at %s', 'wpmcp'),
                '<code>' . esc_html((string) wp_parse_url($request['client_id'], PHP_URL_HOST)) . '</code>'
            ) . '</p>';
        }
        // A private-use scheme redirect (com.example.app:/cb) has no host:
        // name the scheme and say it goes to an app on this device.
        $back_to = '' !== $host
            ? '<code>' . esc_html($host) . '</code>'
            : sprintf(
                /* translators: %s: redirect URI scheme, such as com.example.app: */
                esc_html__('%s, an app on this device', 'wpmcp'),
                '<code>' . esc_html(strtolower((string) wp_parse_url($request['redirect_uri'], PHP_URL_SCHEME)) . ':') . '</code>'
            );
        $body .= '<p>' . sprintf(
            /* translators: 1: user display name, 2: site name, 3: redirect host. */
            esc_html__('Signed in as %1$s on %2$s. After you decide, you will be sent back to %3$s.', 'wpmcp'),
            '<strong>' . esc_html($user->display_name) . '</strong>',
            '<strong>' . esc_html(get_bloginfo('name')) . '</strong>',
            $back_to
        ) . '</p>';
        $body .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        $body .= '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        $body .= wp_nonce_field(self::NONCE_ACTION, '_wpnonce', true, false);
        foreach ($params as $key => $value) {
            $body .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
        }
        if ('' !== $notice) {
            $body .= '<p class="limit" role="status">' . esc_html($notice) . '</p>';
        }
        // A client that appeared moments ago may be one an attacker just
        // registered to phish this approval.
        if ($since > 0 && time() - $since < self::RECENT_CLIENT_SECONDS) {
            $body .= '<p class="limit" role="alert">' . esc_html__('This app was registered a few minutes ago. Connect only if you just started this connection yourself.', 'wpmcp') . '</p>';
        }
        $body .= '<fieldset><legend>' . esc_html__('What may it do?', 'wpmcp') . '</legend>';
        $first = true;
        foreach ($options as $value => [$label, $help]) {
            $body .= '<label class="choice"><input type="radio" name="access" value="' . esc_attr((string) $value) . '"' . ($first ? ' checked' : '') . '> '
                . '<span><strong>' . esc_html($label) . '</strong><br><span class="help">' . esc_html($help) . '</span></span></label>';
            $first = false;
        }
        $body .= '</fieldset>';
        $body .= '<p class="note">' . esc_html__('Whatever you choose, it can never do more than your own account can. A site owner can change this later on the WPMCP Connection screen.', 'wpmcp') . '</p>';
        $body .= '<p class="actions"><button type="submit" name="decision" value="allow" class="primary">' . esc_html__('Allow', 'wpmcp') . '</button> '
            . '<button type="submit" name="decision" value="deny">' . esc_html__('Deny', 'wpmcp') . '</button></p>';
        $body .= '</form>';

        return self::document($title, $body);
    }

    /** @param array<string, string> $args */
    private static function back(string $redirect_uri, array $args): string
    {
        $args = array_filter($args, static fn (string $v): bool => '' !== $v);

        return add_query_arg(array_map('rawurlencode', $args), $redirect_uri);
    }

    /**
     * The request parameters the screen carries, as sanitized strings.
     * Anything else is dropped, and a non-string value is dropped rather
     * than coerced. A value that is matched against what the client
     * registered and that the sanitizer would change is dropped (clean()),
     * so the request fails validation instead of being trimmed into one
     * that passes.
     *
     * @return array<string, string>
     */
    private static function pick(array $params): array
    {
        $out = [];
        foreach (self::PARAMS as $key) {
            if (isset($params[ $key ]) && is_string($params[ $key ])) {
                $out[ $key ] = self::clean($key, $params[ $key ]);
            }
        }

        return $out;
    }

    /** Parameters compared with what the client registered or sent before. */
    private const EXACT = ['client_id', 'redirect_uri', 'resource', 'code_challenge'];

    /**
     * What a request read of an EXACT parameter accepts: printable ASCII
     * with no space, tab, newline or NUL anywhere. Anything else is
     * refused, never trimmed.
     */
    private const EXACT_PATTERN = '/\A[\x21-\x7E]+\z/';

    /**
     * $value through sanitize_text_field(). For a parameter in EXACT, a
     * value the sanitizer would change becomes '' instead: a redirect_uri
     * with a stray space, tab, newline or NUL is refused as unregistered
     * rather than trimmed into the address the client registered.
     */
    private static function clean(string $key, string $value): string
    {
        $clean = sanitize_text_field($value);

        return (! in_array($key, self::EXACT, true) || $clean === $value) ? $clean : '';
    }

    private static function str($value): string
    {
        return is_string($value) ? $value : '';
    }

    /** Style handle of the screen's stylesheet, src/Admin/assets/oauth-consent.css. */
    public const STYLE_HANDLE = 'wpmcp-oauth-consent';

    /**
     * The screen is a document of its own, not a wp-admin page, so its
     * stylesheet is registered here and printed in its head through
     * WP_Styles, as wp-login.php prints its own.
     */
    private static function styles(): string
    {
        if (! wp_style_is(self::STYLE_HANDLE, 'registered')) {
            wp_register_style(self::STYLE_HANDLE, Screen_Assets::url('oauth-consent.css'), [], Screen_Assets::version());
        }

        ob_start();
        wp_styles()->do_item(self::STYLE_HANDLE);

        return (string) ob_get_clean();
    }

    private static function document(string $title, string $body): string
    {
        return '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            . '<title>' . esc_html($title) . '</title>'
            . self::styles()
            . '</head><body><main>'
            . $body
            . '</main></body></html>';
    }
}
