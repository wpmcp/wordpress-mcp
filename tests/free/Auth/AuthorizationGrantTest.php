<?php

namespace WPMCP\Tests\Free\Auth;

use WPMCP\Auth\Authorization_Grant;
use WPMCP\Auth\Client_Store;
use WPMCP\Auth\Code_Store;
use WPMCP\Governance\Governance_Audit_Log;

/**
 * Authorization_Grant::authorize() is the programmatic core behind the
 * authorization endpoint: given a validated request (client_id,
 * redirect_uri, PKCE challenge+method) and the currently logged-in WP user,
 * it issues a single-use authorization code bound to that user's consent.
 *
 * Scope note: this plugin does NOT implement an interactive consent-screen
 * UI (a user clicking "Allow"/"Deny" in a browser). What is implemented and
 * tested here is the binding step an interactive flow would call once
 * consent is obtained: a currently-logged-in WP user is required, and every
 * PKCE/client/redirect_uri validation OAuth 2.1 requires at authorization
 * time (not just at token exchange) is enforced before a code is ever
 * issued, since S256 must be rejected as early as possible, not deferred to
 * the token endpoint.
 */
class AuthorizationGrantTest extends \WP_UnitTestCase
{
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const REFUSAL   = 'redirect_uri does not match a redirect_uri registered for this client.';

    protected function setUp(): void
    {
        parent::setUp();
        delete_option(Client_Store::OPTION);
        delete_option(Code_Store::OPTION);
        delete_option(Governance_Audit_Log::OPTION);
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        delete_option(Client_Store::OPTION);
        delete_option(Code_Store::OPTION);
        delete_option(Governance_Audit_Log::OPTION);
        wp_set_current_user(0);
        parent::tearDown();
    }

    private function register_client(): array
    {
        return Client_Store::create(['Test App'], ['https://example.com/cb']);
    }

    private function logged_in_user(): int
    {
        $user = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($user);
        return $user;
    }

    public function test_happy_path_issues_a_code_bound_to_the_current_user(): void
    {
        $client = $this->register_client();
        $user   = $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'read',
        ]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('code', $result);

        $record = Code_Store::consume($result['code']);
        $this->assertSame($user, $record['user_id']);
        $this->assertSame($client['client_id'], $record['client_id']);
        $this->assertSame('https://example.com/cb', $record['redirect_uri']);
        $this->assertSame(self::CHALLENGE, $record['code_challenge']);
    }

    public function test_no_logged_in_user_is_rejected(): void
    {
        $client = $this->register_client();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('login_required', $result->get_error_code());
    }

    public function test_missing_code_challenge_is_rejected(): void
    {
        $client = $this->register_client();
        $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type' => 'code',
            'client_id'     => $client['client_id'],
            'redirect_uri'  => 'https://example.com/cb',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_request', $result->get_error_code());
    }

    public function test_plain_code_challenge_method_is_rejected(): void
    {
        $client = $this->register_client();
        $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'plain',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_request', $result->get_error_code());
    }

    public function test_unsupported_response_type_is_rejected(): void
    {
        $client = $this->register_client();
        $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'token',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('unsupported_response_type', $result->get_error_code());
    }

    public function test_unknown_client_id_is_rejected(): void
    {
        $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => 'no-such-client',
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_client', $result->get_error_code());
    }

    public function test_redirect_uri_not_registered_for_the_client_is_rejected(): void
    {
        $client = $this->register_client();
        $this->logged_in_user();

        $result = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://attacker.example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_request', $result->get_error_code());
    }

    public function test_successful_authorization_is_audited(): void
    {
        $client = $this->register_client();
        $this->logged_in_user();

        Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $entries = Governance_Audit_Log::list();
        $this->assertSame('oauth/authorize', $entries[0]['ability']);
        $this->assertTrue($entries[0]['allowed']);
    }

    // Issue #1351: which redirect_uri a client may ask for. validate() is
    // the one place a requested redirect_uri is compared with the registered
    // ones; the consent screen and the authorization endpoint both go
    // through it (LoopbackRedirectPortTest covers them end to end).

    /**
     * What validate() answers when a client that registered $registered
     * asks to be sent back to $requested.
     *
     * @param string[] $registered
     */
    private function redirect_check(array $registered, string $requested): array|\WP_Error
    {
        $client = Client_Store::create(['Test App'], $registered);
        $this->logged_in_user();

        return Authorization_Grant::validate([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => $requested,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'mcp',
        ]);
    }

    /**
     * RFC 8252 section 7.3: any port must be allowed for a loopback redirect
     * at the time of the request, and section 8.4: an exact match is
     * required except for the port. The request's own address is what comes
     * back, since that is where the app listens.
     *
     * @dataProvider loopback_redirects_on_another_port
     * @param string[] $registered
     */
    public function test_a_loopback_redirect_may_differ_from_the_registered_one_in_its_port(array $registered, string $requested): void
    {
        $result = $this->redirect_check($registered, $requested);

        $this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
        $this->assertSame($requested, $result['redirect_uri'], 'The address the app asked for is kept, never the registered one.');
    }

    /** @return array<string, array{string[], string}> */
    public static function loopback_redirects_on_another_port(): array
    {
        return [
            'IPv4, a port is added'            => [['http://127.0.0.1/callback'], 'http://127.0.0.1:8765/callback'],
            'IPv4, the port changes'           => [['http://127.0.0.1:3000/callback'], 'http://127.0.0.1:49152/callback'],
            'IPv4, the port is left out'       => [['http://127.0.0.1:3000/callback'], 'http://127.0.0.1/callback'],
            'IPv4, port 80 is spelled out'     => [['http://127.0.0.1/callback'], 'http://127.0.0.1:80/callback'],
            'IPv6, a port is added'            => [['http://[::1]/callback'], 'http://[::1]:8765/callback'],
            'IPv6, the port changes'           => [['http://[::1]:3000/cb'], 'http://[::1]:61023/cb'],
            'localhost, a port is added'       => [['http://localhost/callback'], 'http://localhost:3118/callback'],
            'localhost, the lowest port'       => [['http://localhost:33418/cb'], 'http://localhost:1/cb'],
            'localhost, the highest port'      => [['http://localhost:33418/cb'], 'http://localhost:65535/cb'],
            'the example in RFC 8252'          => [['http://127.0.0.1/oauth2redirect/example-provider'], 'http://127.0.0.1:51004/oauth2redirect/example-provider'],
            'a registered query is kept'       => [['http://127.0.0.1/callback?source=app'], 'http://127.0.0.1:8765/callback?source=app'],
            'an address without a path'        => [['http://127.0.0.1'], 'http://127.0.0.1:8765'],
            'an address that ends in a slash'  => [['http://127.0.0.1/'], 'http://127.0.0.1:8765/'],
            'a query without a path'           => [['http://localhost?from=app'], 'http://localhost:8765?from=app'],
            'not the first registered address' => [['https://app.example.com/cb', 'http://localhost/callback', 'http://127.0.0.1/callback'], 'http://127.0.0.1:8765/callback'],
        ];
    }

    /**
     * An exact match is accepted as before, whatever the address looks
     * like: the port rule adds to it and takes nothing away.
     *
     * @dataProvider redirects_registered_exactly
     */
    public function test_a_redirect_registered_exactly_is_accepted_whatever_its_form(string $uri): void
    {
        $result = $this->redirect_check(['https://other.example.com/cb', $uri], $uri);

        $this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
        $this->assertSame($uri, $result['redirect_uri']);
    }

    /** @return array<string, array{string}> */
    public static function redirects_registered_exactly(): array
    {
        return [
            'https'                              => ['https://app.example.com/cb'],
            'https with a port'                  => ['https://app.example.com:8443/cb'],
            'a custom scheme'                    => ['com.example.app:/callback'],
            'a loopback address with its port'   => ['http://127.0.0.1:3000/callback'],
            'a loopback address in upper case'   => ['HTTP://LOCALHOST/cb'],
            'a loopback port with a leading zero' => ['http://127.0.0.1:08765/cb'],
        ];
    }

    /**
     * Only the port may differ, only on http://127.0.0.1, http://[::1] and
     * http://localhost, and only when both addresses are written plainly:
     * nothing between the scheme and the host, a decimal port from 1 to
     * 65535, then the same path and query. The three hosts are not
     * interchangeable. Everything else needs an exact match.
     *
     * @dataProvider redirects_that_differ_in_more_than_a_loopback_port
     * @param string[] $registered
     */
    public function test_any_other_difference_from_the_registered_redirect_is_refused(array $registered, string $requested): void
    {
        $result = $this->redirect_check($registered, $requested);

        $this->assertInstanceOf(\WP_Error::class, $result, 'Accepted ' . wp_json_encode($requested) . ' for ' . wp_json_encode($registered));
        $this->assertSame('invalid_request', $result->get_error_code());
        $this->assertSame(self::REFUSAL, $result->get_error_message());
    }

    /** @return array<string, array{string[], string}> */
    public static function redirects_that_differ_in_more_than_a_loopback_port(): array
    {
        $ipv4      = ['http://127.0.0.1/callback'];
        $localhost = ['http://localhost/callback'];

        return [
            // A port difference anywhere but on the three loopback hosts over http.
            'https, a port is added'                    => [['https://app.example.com/cb'], 'https://app.example.com:8443/cb'],
            'https, the default port is spelled out'    => [['https://app.example.com/cb'], 'https://app.example.com:443/cb'],
            'https, the port is left out'               => [['https://app.example.com:8443/cb'], 'https://app.example.com/cb'],
            'https, the port changes'                   => [['https://app.example.com:8443/cb'], 'https://app.example.com:9443/cb'],
            'http on a public host'                     => [['http://attacker.example/cb'], 'http://attacker.example:8765/cb'],
            'http on a private network address'         => [['http://192.168.1.10/cb'], 'http://192.168.1.10:8765/cb'],
            'http on the unspecified address'           => [['http://0.0.0.0/cb'], 'http://0.0.0.0:8765/cb'],
            'another address in 127.0.0.0/8'            => [['http://127.0.0.2/cb'], 'http://127.0.0.2:8765/cb'],
            'the short form of 127.0.0.1'               => [['http://127.1/cb'], 'http://127.1:8765/cb'],
            '127.0.0.1 as one number'                   => [['http://2130706433/cb'], 'http://2130706433:8765/cb'],
            'the long form of ::1'                      => [['http://[0:0:0:0:0:0:0:1]/cb'], 'http://[0:0:0:0:0:0:0:1]:8765/cb'],
            'the mapped IPv6 form of 127.0.0.1'         => [['http://[::ffff:127.0.0.1]/cb'], 'http://[::ffff:127.0.0.1]:8765/cb'],
            '::1 without brackets'                      => [['http://::1/cb'], 'http://::1:8765/cb'],
            'localhost with a trailing dot'             => [['http://localhost./cb'], 'http://localhost.:8765/cb'],
            'a name under localhost'                    => [['http://app.localhost/cb'], 'http://app.localhost:8765/cb'],
            'localhost in upper case'                   => [['http://LOCALHOST/cb'], 'http://LOCALHOST:8765/cb'],
            'the scheme in upper case'                  => [['HTTP://127.0.0.1/cb'], 'HTTP://127.0.0.1:8765/cb'],
            'https on 127.0.0.1'                        => [['https://127.0.0.1/cb'], 'https://127.0.0.1:8765/cb'],
            'https on localhost'                        => [['https://localhost/cb'], 'https://localhost:8765/cb'],
            'a custom scheme on 127.0.0.1'              => [['com.example.app://127.0.0.1/cb'], 'com.example.app://127.0.0.1:8765/cb'],
            'another scheme on 127.0.0.1'               => [['ws://127.0.0.1/cb'], 'ws://127.0.0.1:8765/cb'],

            // The loopback hosts are not interchangeable.
            'localhost for a registered 127.0.0.1'      => [$ipv4, 'http://localhost:8765/callback'],
            'localhost for 127.0.0.1, without a port'   => [$ipv4, 'http://localhost/callback'],
            '127.0.0.1 for a registered localhost'      => [$localhost, 'http://127.0.0.1:8765/callback'],
            '::1 for a registered 127.0.0.1'            => [$ipv4, 'http://[::1]:8765/callback'],
            '127.0.0.1 for a registered ::1'            => [['http://[::1]/callback'], 'http://127.0.0.1:8765/callback'],
            'an address that starts with 127.0.0.1'     => [$ipv4, 'http://127.0.0.10:8765/callback'],

            // The path and the query stay exact.
            'another path'                              => [$ipv4, 'http://127.0.0.1:8765/other'],
            'a longer path'                             => [$ipv4, 'http://127.0.0.1:8765/callback/extra'],
            'a shorter path'                            => [$ipv4, 'http://127.0.0.1:8765/callbac'],
            'the path in another case'                  => [$ipv4, 'http://127.0.0.1:8765/Callback'],
            'a trailing slash'                          => [$ipv4, 'http://127.0.0.1:8765/callback/'],
            'no path'                                   => [$ipv4, 'http://127.0.0.1:8765'],
            'a slash for a registered empty path'       => [['http://127.0.0.1'], 'http://127.0.0.1:8765/'],
            'a path that only resolves to it'           => [$ipv4, 'http://127.0.0.1:8765/x/../callback'],
            'a percent-encoded letter in the path'      => [$ipv4, 'http://127.0.0.1:8765/%63allback'],
            'an added query'                            => [$ipv4, 'http://127.0.0.1:8765/callback?x=1'],
            'an added empty query'                      => [$ipv4, 'http://127.0.0.1:8765/callback?'],
            'an added fragment'                         => [$ipv4, 'http://127.0.0.1:8765/callback#x'],
            'a dropped query'                           => [['http://127.0.0.1/callback?source=app'], 'http://127.0.0.1:8765/callback'],
            'a changed query'                           => [['http://127.0.0.1/callback?source=app'], 'http://127.0.0.1:8765/callback?source=other'],
            'a longer query'                            => [['http://127.0.0.1/callback?source=app'], 'http://127.0.0.1:8765/callback?source=app&x=1'],
            'another port and another path'             => [['http://127.0.0.1:3000/callback'], 'http://127.0.0.1:8765/other'],

            // Nothing may stand between the scheme and the host, or after the port.
            'the loopback address as userinfo'          => [$ipv4, 'http://127.0.0.1:8765@attacker.example/callback'],
            'localhost as userinfo'                     => [$localhost, 'http://localhost:8765@attacker.example/callback'],
            'another host as userinfo'                  => [$ipv4, 'http://attacker.example@127.0.0.1:8765/callback'],
            'another host before a backslash'           => [$ipv4, 'http://attacker.example\\@127.0.0.1:8765/callback'],
            'another host after a backslash'            => [$ipv4, 'http://127.0.0.1:8765\\@attacker.example/callback'],
            'another host after a backslash, then port' => [$ipv4, 'http://127.0.0.1\\@attacker.example:8765/callback'],
            'a user and a password'                     => [$ipv4, 'http://user:pw@127.0.0.1:8765/callback'],
            'a host that starts with 127.0.0.1'         => [$ipv4, 'http://127.0.0.1.attacker.example:8765/callback'],
            'a host that starts with localhost'         => [$localhost, 'http://localhost.attacker.example:8765/callback'],
            'a host after the port'                     => [$ipv4, 'http://127.0.0.1:8765.attacker.example/callback'],
            'another host in the path'                  => [$ipv4, 'http://127.0.0.1:8765/callback@attacker.example'],
            'another host in a query'                   => [$ipv4, 'http://127.0.0.1:8765?@attacker.example/callback'],

            // Both addresses must be written plainly: an odd registered one matches only itself.
            'userinfo on both sides'                    => [['http://user@127.0.0.1/cb'], 'http://user@127.0.0.1:8765/cb'],
            'the address as userinfo on both sides'     => [['http://127.0.0.1@attacker.example/cb'], 'http://127.0.0.1:8765@attacker.example/cb'],
            'localhost as userinfo on both sides'       => [['http://localhost@attacker.example/cb'], 'http://localhost:8765@attacker.example/cb'],
            'a lookalike host on both sides'            => [['http://127.0.0.1.attacker.example/cb'], 'http://127.0.0.1:8765.attacker.example/cb'],
            'a backslash before the host on both sides' => [['http://attacker.example\\@127.0.0.1/cb'], 'http://attacker.example\\@127.0.0.1:8765/cb'],
            'a backslash in the path on both sides'     => [['http://127.0.0.1/cb\\x'], 'http://127.0.0.1:8765/cb\\x'],
            'a space in the path on both sides'         => [['http://127.0.0.1/cb x'], 'http://127.0.0.1:8765/cb x'],
            'a fragment on both sides'                  => [['http://127.0.0.1/cb#frag'], 'http://127.0.0.1:8765/cb#frag'],
            'a newline at the end on both sides'        => [["http://127.0.0.1/cb\n"], "http://127.0.0.1:8765/cb\n"],
            'a registered port with a leading zero'     => [['http://127.0.0.1:08765/cb'], 'http://127.0.0.1:8765/cb'],
            'a registered port 0'                       => [['http://127.0.0.1:0/cb'], 'http://127.0.0.1:8765/cb'],
            'a registered empty port'                   => [['http://127.0.0.1:/cb'], 'http://127.0.0.1:8765/cb'],
            'a registered port above 65535'             => [['http://127.0.0.1:99999/cb'], 'http://127.0.0.1:8765/cb'],

            // Only a real port counts as a port.
            'an empty port'                             => [$ipv4, 'http://127.0.0.1:/callback'],
            'port 0'                                    => [$ipv4, 'http://127.0.0.1:0/callback'],
            'port 65536'                                => [$ipv4, 'http://127.0.0.1:65536/callback'],
            'port 99999'                                => [$ipv4, 'http://127.0.0.1:99999/callback'],
            'a six digit port'                          => [$ipv4, 'http://127.0.0.1:123456/callback'],
            'a port with a leading zero'                => [$ipv4, 'http://127.0.0.1:08765/callback'],
            'a port followed by a letter'               => [$ipv4, 'http://127.0.0.1:8765x/callback'],
            'a signed port'                             => [$ipv4, 'http://127.0.0.1:+8765/callback'],
            'a negative port'                           => [$ipv4, 'http://127.0.0.1:-8765/callback'],
            'a port after a space'                      => [$ipv4, 'http://127.0.0.1: 8765/callback'],
            'two ports'                                 => [$ipv4, 'http://127.0.0.1:8765:9/callback'],
            'a port with a decimal point'               => [$ipv4, 'http://127.0.0.1:8765.0/callback'],
            'a port in exponent form'                   => [$ipv4, 'http://127.0.0.1:1e3/callback'],
            'a port in full-width digits'               => [$ipv4, "http://127.0.0.1:\u{FF18}\u{FF17}\u{FF16}\u{FF15}/callback"],
            'a tab inside the port'                     => [$ipv4, "http://127.0.0.1:87\t65/callback"],

            // Spelling and stray bytes.
            'the scheme in upper case, requested'       => [$ipv4, 'HTTP://127.0.0.1:8765/callback'],
            'the host in upper case, requested'         => [$localhost, 'http://LOCALHOST:8765/callback'],
            'a trailing newline'                        => [$ipv4, "http://127.0.0.1:8765/callback\n"],
            'a trailing carriage return and newline'    => [$ipv4, "http://127.0.0.1:8765/callback\r\n"],
            'a trailing space'                          => [$ipv4, 'http://127.0.0.1:8765/callback '],
            'a leading space'                           => [$ipv4, ' http://127.0.0.1:8765/callback'],
            'a trailing NUL byte'                       => [$ipv4, "http://127.0.0.1:8765/callback\0"],
            'one slash after the scheme'                => [$ipv4, 'http:/127.0.0.1:8765/callback'],
            'backslashes for slashes'                   => [$ipv4, 'http:\\\\127.0.0.1:8765\\callback'],
            'a backslash before the path'               => [$ipv4, 'http://127.0.0.1:8765\\callback'],
            'no scheme'                                 => [$ipv4, '//127.0.0.1:8765/callback'],
            'no scheme and no slashes'                  => [$ipv4, '127.0.0.1:8765/callback'],
            'no redirect_uri'                           => [$ipv4, ''],
            'a client with no registered address'       => [[], 'http://127.0.0.1:8765/callback'],
        ];
    }

    /**
     * A stored row is not trusted to hold only strings: an entry of another
     * type matches nothing, by value or by the port rule, and does not stop
     * the string entries beside it from matching.
     */
    public function test_a_stored_entry_that_is_not_a_string_matches_nothing(): void
    {
        update_option(Client_Store::OPTION, [
            'client_odd' => [
                'client_id'          => 'client_odd',
                'client_secret_hash' => '',
                'client_name'        => 'Odd Row',
                'redirect_uris'      => [8765, null, ['http://127.0.0.1/callback'], 'http://localhost/callback'],
                'created_at'         => time(),
                'fingerprint'        => '',
            ],
        ]);
        $this->logged_in_user();
        $ask = static fn (string $redirect_uri): array|\WP_Error => Authorization_Grant::validate([
            'response_type'         => 'code',
            'client_id'             => 'client_odd',
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ]);

        $this->assertInstanceOf(\WP_Error::class, $ask('8765'));
        $this->assertInstanceOf(\WP_Error::class, $ask(''));
        $this->assertInstanceOf(\WP_Error::class, $ask('http://127.0.0.1:8765/callback'));

        $beside = $ask('http://localhost:8765/callback');
        $this->assertIsArray($beside, is_wp_error($beside) ? $beside->get_error_message() : '');
    }

    /**
     * A stored row without a list of redirect URIs has registered none, so
     * whatever is asked of it is refused like any other unregistered
     * address, instead of ending the request with a TypeError.
     *
     * @dataProvider rows_without_a_list_of_redirects
     * @param array<string, mixed> $row
     */
    public function test_a_stored_row_without_a_list_of_redirects_is_refused(array $row): void
    {
        update_option(Client_Store::OPTION, ['client_odd' => ['client_id' => 'client_odd', 'client_name' => 'Odd Row'] + $row]);
        $this->logged_in_user();

        foreach (['http://127.0.0.1/callback', 'http://127.0.0.1:8765/callback', ''] as $requested) {
            $result = Authorization_Grant::validate([
                'response_type'         => 'code',
                'client_id'             => 'client_odd',
                'redirect_uri'          => $requested,
                'code_challenge'        => self::CHALLENGE,
                'code_challenge_method' => 'S256',
            ]);

            $this->assertInstanceOf(\WP_Error::class, $result, 'Accepted ' . wp_json_encode($requested));
            $this->assertSame('invalid_request', $result->get_error_code());
            $this->assertSame(self::REFUSAL, $result->get_error_message());
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function rows_without_a_list_of_redirects(): array
    {
        return [
            'no redirect_uris at all'  => [[]],
            'redirect_uris is null'    => [['redirect_uris' => null]],
            'redirect_uris is a string' => [['redirect_uris' => 'http://127.0.0.1/callback']],
        ];
    }
}
