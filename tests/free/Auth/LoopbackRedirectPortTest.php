<?php

namespace WPMCP\Tests\Free\Auth;

use WPMCP\Admin\OAuth_Consent_Page;
use WPMCP\Auth\Client_Access;
use WPMCP\Auth\Client_Metadata_Document;
use WPMCP\Auth\Client_Store;
use WPMCP\Auth\Code_Store;
use WPMCP\Auth\Endpoints;
use WPMCP\Auth\Refresh_Token_Store;
use WPMCP\Auth\Token_Store;
use WPMCP\Governance\Governance_Audit_Log;

/**
 * Issue #1351: OAuth sign-in refused a loopback redirect_uri whose port was
 * not the registered one.
 *
 * A native app listens on a free port of the user's own machine and asks to
 * be sent back there, so the port is not known when the app registers or
 * when its client metadata document is published. RFC 8252 section 7.3: the
 * authorization server MUST allow any port for a loopback redirect, and
 * section 8.4: an exact match is required except for the port. OAuth 2.1
 * (draft 13, section 4.1.1) says the same of "a localhost URI", which is
 * what the app in the issue sends: http://localhost:<free port>/callback
 * against a document that lists http://localhost/callback.
 *
 * Every test here goes through the doors a sign-in really takes: the REST
 * authorization address the browser is sent to, the consent screen it lands
 * on (OAuth_Consent_Page::render() and decide() are what the admin-post
 * handler calls with the query and with the posted form), the REST form of
 * the authorization endpoint, dynamic client registration and the token
 * endpoint.
 */
class LoopbackRedirectPortTest extends \WP_Test_REST_TestCase
{
    /** The client in the issue: a native app known by its metadata document. */
    private const APP = 'https://claude.ai/oauth/claude-code-client-metadata';

    /** What that document lists, read on 2026-12-03. Neither has a port. */
    private const DOCUMENT_REDIRECTS = ['http://localhost/callback', 'http://127.0.0.1/callback'];

    /** The redirect_uri of the request in the issue. */
    private const REPORTED = 'http://127.0.0.1:8765/callback';

    private const REFUSAL   = 'redirect_uri does not match a redirect_uri registered for this client.';
    private const VERIFIER  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    private \WP_REST_Server $server;

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reset_state();

        add_filter('wpmcp_oauth_enabled', '__return_true');
        add_filter('pre_http_request', [$this, 'serve_document'], 10, 3);
        add_filter('wpmcp_remote_host_addresses', [$this, 'public_addresses'], 10, 2);

        global $wp_rest_server;
        $wp_rest_server = new \WP_REST_Server();
        $this->server   = $wp_rest_server;
        do_action('rest_api_init', $wp_rest_server);

        // The issue: "as an administrator".
        $this->user = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->user);
    }

    protected function tearDown(): void
    {
        remove_filter('wpmcp_oauth_enabled', '__return_true');
        remove_filter('pre_http_request', [$this, 'serve_document'], 10);
        remove_filter('wpmcp_remote_host_addresses', [$this, 'public_addresses'], 10);
        $this->reset_state();
        wp_set_current_user(0);
        parent::tearDown();
    }

    private function reset_state(): void
    {
        foreach (
            [
                Client_Store::OPTION,
                Code_Store::OPTION,
                Token_Store::OPTION,
                Refresh_Token_Store::OPTION,
                Client_Access::OPTION,
                Governance_Audit_Log::OPTION,
                Client_Metadata_Document::REGISTRY_OPTION,
                Client_Metadata_Document::APPROVAL_OPTION,
            ] as $option
        ) {
            delete_option($option);
        }
        Client_Metadata_Document::flush_cache(self::APP);
    }

    /** The app's metadata document, in place of the network. */
    public function serve_document($pre, array $args, string $url): array
    {
        $found = self::APP === $url;

        return [
            'headers'  => ['content-type' => 'application/json'],
            'body'     => $found ? (string) wp_json_encode([
                'client_id'                  => self::APP,
                'client_name'                => 'Claude Code',
                'redirect_uris'              => self::DOCUMENT_REDIRECTS,
                'grant_types'                => ['authorization_code', 'refresh_token'],
                'response_types'             => ['code'],
                'token_endpoint_auth_method' => 'none',
            ]) : '',
            'response' => ['code' => $found ? 200 : 404, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    /** @return string[] A public address, so the fetch guard needs no DNS. */
    public function public_addresses($addresses, string $host): array
    {
        return ['93.184.216.34'];
    }

    // The steps of a sign-in.

    private function rest(string $method, string $route, array $params): \WP_REST_Response
    {
        $request = new \WP_REST_Request($method, '/' . Endpoints::NAMESPACE . $route);
        if ('GET' === $method) {
            $request->set_query_params($params);
        } else {
            $request->set_body_params($params);
        }

        return $this->server->dispatch($request);
    }

    /** The authorization request an app opens in the browser. */
    private function authorization_request(string $client_id, string $redirect_uri): array
    {
        return [
            'response_type'         => 'code',
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'mcp',
            'state'                 => 'xyz-123',
        ];
    }

    /**
     * The browser opens the authorization address: the REST route answers
     * with a redirect to the consent screen, and the screen is rendered from
     * that address's query, as the admin-post handler does with $_GET.
     */
    private function consent_screen(array $request): string
    {
        $response = $this->rest('GET', '/oauth/authorize', $request);
        $this->assertSame(302, $response->get_status());

        $location = (string) ($response->get_headers()['Location'] ?? '');
        $this->assertStringStartsWith(admin_url('admin-post.php') . '?', $location);

        $query = [];
        parse_str((string) substr((string) strstr($location, '?'), 1), $query);
        $this->assertSame(OAuth_Consent_Page::ACTION, $query['action'] ?? null);
        $this->assertSame($request['redirect_uri'], $query['redirect_uri'] ?? null, 'The redirect_uri reaches the consent screen as the app sent it.');

        return (new OAuth_Consent_Page())->render($query);
    }

    /** The words of the refusal page, or '' when the screen shows the consent form. */
    private static function refusal(string $html): string
    {
        if (str_contains($html, '<form')) {
            return '';
        }
        $main = 1 === preg_match('~<main>(.*)</main>~s', $html, $m) ? $m[1] : $html;

        return trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace('</', ' </', $main))));
    }

    /** @return array<string, string> The hidden fields of the consent form, which the browser posts back. */
    private static function hidden_fields(string $html): array
    {
        $fields   = [];
        $previous = libxml_use_internal_errors(true);
        $dom      = new \DOMDocument();
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($dom->getElementsByTagName('input') as $input) {
            if ('hidden' === $input->getAttribute('type')) {
                $fields[ $input->getAttribute('name') ] = $input->getAttribute('value');
            }
        }

        return $fields;
    }

    /** A posted decision for $request, as the admin-post handler passes it to decide(). */
    private function decide(array $request, string $decision): string|\WP_Error
    {
        return (new OAuth_Consent_Page())->decide($request + [
            'decision' => $decision,
            'access'   => 'full',
            '_wpnonce' => wp_create_nonce(OAuth_Consent_Page::NONCE_ACTION),
        ]);
    }

    /** @return array<string, string> The query the browser carries back to the app. */
    private static function carried_back(string $location): array
    {
        $query = [];
        parse_str((string) substr((string) strstr($location, '?'), 1), $query);

        return $query;
    }

    /** The user allows $redirect_uri for $client_id; returns the code the app receives. */
    private function allowed_code(string $client_id, string $redirect_uri): string
    {
        $location = self::outcome($this->decide($this->authorization_request($client_id, $redirect_uri), 'allow'));
        $this->assertStringStartsWith($redirect_uri . '?', $location);

        return self::carried_back($location)['code'] ?? '';
    }

    private function token(string $client_id, string $code, string $redirect_uri, string $secret = ''): \WP_REST_Response
    {
        $params = [
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirect_uri,
            'client_id'     => $client_id,
            'code_verifier' => self::VERIFIER,
        ];
        if ('' !== $secret) {
            $params['client_secret'] = $secret;
        }

        return $this->rest('POST', '/oauth/token', $params);
    }

    /** Dynamic client registration over REST, as an app does it. */
    private function register(string $redirect_uri): array
    {
        $response = $this->rest('POST', '/oauth/register', [
            'client_name'   => 'Desk App',
            'redirect_uris' => [$redirect_uri],
        ]);
        $this->assertSame(201, $response->get_status(), self::outcome($response));

        return (array) $response->get_data();
    }

    /** What a step answered, in words a failure message can show. */
    private static function outcome(mixed $result): string
    {
        if (is_wp_error($result)) {
            return $result->get_error_code() . ': ' . $result->get_error_message();
        }
        if ($result instanceof \WP_REST_Response) {
            return $result->get_status() . ' ' . wp_json_encode($result->get_data());
        }

        return is_string($result) ? $result : (string) wp_json_encode($result);
    }

    /**
     * A whole sign-in, as the app and the browser do it: the browser opens
     * the authorization address and lands on the consent screen, the user
     * allows, the browser is sent back to the app, and the app trades the
     * code for tokens with the redirect_uri it started with.
     *
     * @return array<string, mixed> The token response.
     */
    private function sign_in(string $client_id, string $redirect_uri, string $secret = ''): array
    {
        $html = $this->consent_screen($this->authorization_request($client_id, $redirect_uri));
        $this->assertSame('', self::refusal($html), 'The consent screen is shown.');

        $form = self::hidden_fields($html);
        $this->assertSame($redirect_uri, $form['redirect_uri'] ?? null, 'The form carries the address the app asked for.');

        $location = self::outcome((new OAuth_Consent_Page())->decide($form + ['decision' => 'allow', 'access' => 'full']));
        $this->assertStringStartsWith(
            $redirect_uri . (str_contains($redirect_uri, '?') ? '&' : '?'),
            $location,
            'The browser goes back to the address the app asked for, with its port.'
        );
        $this->assertSame($location, wp_sanitize_redirect($location), 'wp_redirect() sends that Location as it is.');

        $back = self::carried_back($location);
        $this->assertSame('xyz-123', $back['state'] ?? null);
        $this->assertNotEmpty($back['code'] ?? '');

        $response = $this->token($client_id, (string) $back['code'], $redirect_uri, $secret);
        $this->assertSame(200, $response->get_status(), self::outcome($response));

        return (array) $response->get_data();
    }

    /**
     * A request that must be refused at every door of the authorization
     * step: the consent screen shows no form, a posted decision (allow or
     * deny) sends the browser nowhere, the REST form of the endpoint answers
     * invalid_request, and no code is issued.
     */
    private function assert_refused_at_every_door(string $client_id, string $redirect_uri): void
    {
        $request = $this->authorization_request($client_id, $redirect_uri);
        $shown   = wp_json_encode($redirect_uri);

        $this->assertStringContainsString(self::REFUSAL, self::refusal($this->consent_screen($request)), "The consent screen accepted {$shown}.");

        foreach (['allow', 'deny'] as $decision) {
            $this->assertSame('invalid_request: ' . self::REFUSAL, self::outcome($this->decide($request, $decision)), "A posted {$decision} was accepted for {$shown}.");
        }

        $response = $this->rest('POST', '/oauth/authorize', $request);
        $this->assertSame(400, $response->get_status(), "The authorization endpoint accepted {$shown}.");
        $this->assertSame('invalid_request', $response->get_data()['error'] ?? null);
        $this->assertSame(self::REFUSAL, $response->get_data()['error_description'] ?? null);

        $this->assertSame([], get_option(Code_Store::OPTION, []), 'No code is issued.');
    }

    // Acceptance criterion 1: the request in the issue reaches the consent screen and completes.

    public function test_the_reported_request_reaches_the_consent_screen(): void
    {
        $html = $this->consent_screen($this->authorization_request(self::APP, self::REPORTED));

        $this->assertSame('', self::refusal($html), 'The consent screen is shown.');
        $this->assertStringContainsString('Claude Code wants to connect to this site', $html);
        $this->assertStringContainsString('<code>127.0.0.1</code>', $html, 'The screen names the host the browser is sent back to.');
        $this->assertSame(self::REPORTED, self::hidden_fields($html)['redirect_uri'] ?? null, 'The form carries the address the app asked for.');

        // The document was admitted with the two addresses it lists.
        $recorded = Client_Metadata_Document::clients()[ self::APP ] ?? [];
        $this->assertSame('seen', $recorded['status'] ?? null);
        $this->assertSame(['localhost', '127.0.0.1'], $recorded['redirect_hosts'] ?? null);
    }

    public function test_the_reported_request_completes_on_the_port_the_app_asked_for(): void
    {
        $location = self::outcome($this->decide($this->authorization_request(self::APP, self::REPORTED), 'allow'));

        $this->assertStringStartsWith(self::REPORTED . '?', $location, 'The browser goes back to the address the app asked for.');
        $this->assertStringStartsNotWith('http://127.0.0.1/callback', $location, 'Never to the registered address: nothing listens there.');
        $this->assertSame($location, wp_sanitize_redirect($location), 'wp_redirect() sends that Location as it is.');

        $back = self::carried_back($location);
        $this->assertSame('xyz-123', $back['state'] ?? null);
        $this->assertNotEmpty($back['code'] ?? '');

        $response = $this->token(self::APP, (string) $back['code'], self::REPORTED);
        $this->assertSame(200, $response->get_status(), self::outcome($response));
        $tokens = (array) $response->get_data();
        $this->assertSame('Bearer', $tokens['token_type'] ?? null);

        $validated = Token_Store::validate((string) $tokens['access_token']);
        $this->assertSame($this->user, $validated['user_id'] ?? null);
        $this->assertSame(self::APP, $validated['client_id'] ?? null);
    }

    public function test_the_authorization_endpoint_binds_the_code_to_the_address_the_app_asked_for(): void
    {
        $response = $this->rest('POST', '/oauth/authorize', $this->authorization_request(self::APP, self::REPORTED));

        $this->assertSame(200, $response->get_status(), self::outcome($response));
        $this->assertNotEmpty($response->get_data()['code'] ?? '');
        $this->assertSame(
            [self::REPORTED],
            array_column((array) get_option(Code_Store::OPTION, []), 'redirect_uri'),
            'The code is bound to the requested address, which the token request must repeat.'
        );
    }

    /**
     * What the app itself sends, read from the installed app: it listens on
     * localhost, on port 3118 or else on a free one, and names its metadata
     * document as client_id.
     *
     * @dataProvider app_redirects
     */
    public function test_the_app_own_localhost_redirect_on_a_free_port_signs_in(string $redirect_uri): void
    {
        $tokens = $this->sign_in(self::APP, $redirect_uri);

        $this->assertSame('Bearer', $tokens['token_type'] ?? null);
        $validated = Token_Store::validate((string) $tokens['access_token']);
        $this->assertSame($this->user, $validated['user_id'] ?? null);
        $this->assertSame(self::APP, $validated['client_id'] ?? null);

        $html = $this->consent_screen($this->authorization_request(self::APP, $redirect_uri));
        $this->assertStringContainsString('<code>localhost</code>', $html, 'The screen names the host the browser is sent back to.');
    }

    /** @return array<string, array{string}> */
    public static function app_redirects(): array
    {
        return [
            'the default port of the app' => ['http://localhost:3118/callback'],
            'a free port'                 => ['http://localhost:54213/callback'],
        ];
    }

    /**
     * The rule is about the loopback address, not about metadata documents:
     * a client that registered itself is held to it the same way, whichever
     * of the three loopback hosts it uses and whether the port is added,
     * changed or left out.
     *
     * @dataProvider registered_and_requested_on_another_port
     */
    public function test_a_registered_client_signs_in_on_any_port_of_its_loopback_address(string $registered, string $requested): void
    {
        $client = $this->register($registered);

        $tokens = $this->sign_in((string) $client['client_id'], $requested, (string) $client['client_secret']);

        $this->assertSame('Bearer', $tokens['token_type'] ?? null);
    }

    /** @return array<string, array{string, string}> */
    public static function registered_and_requested_on_another_port(): array
    {
        return [
            'IPv4, a port is added'            => ['http://127.0.0.1/callback', 'http://127.0.0.1:8765/callback'],
            'IPv4, the port changes'           => ['http://127.0.0.1:3000/callback', 'http://127.0.0.1:49152/callback'],
            'IPv4, the port is left out'       => ['http://127.0.0.1:3000/callback', 'http://127.0.0.1/callback'],
            'IPv6, a port is added'            => ['http://[::1]/callback', 'http://[::1]:8765/callback'],
            'IPv6, the port changes'           => ['http://[::1]:3000/callback', 'http://[::1]:61023/callback'],
            'localhost, the lowest port'       => ['http://localhost:33418/cb', 'http://localhost:1/cb'],
            'localhost, the highest port'      => ['http://localhost:33418/cb', 'http://localhost:65535/cb'],
            'a registered query is kept'       => ['http://127.0.0.1/callback?source=app', 'http://127.0.0.1:8765/callback?source=app'],
            'an address without a path'        => ['http://127.0.0.1', 'http://127.0.0.1:8765'],
        ];
    }

    // Acceptance criterion 2: a different path, host or scheme is still
    // refused, and so is any port difference on a non-loopback address.

    /** @dataProvider another_path_host_or_scheme */
    public function test_a_different_path_host_or_scheme_is_still_refused(string $redirect_uri): void
    {
        $this->assert_refused_at_every_door(self::APP, $redirect_uri);
    }

    /** @return array<string, array{string}> Against a document that lists /callback on localhost and 127.0.0.1. */
    public static function another_path_host_or_scheme(): array
    {
        return [
            'another path'                          => ['http://127.0.0.1:8765/other'],
            'a longer path'                         => ['http://127.0.0.1:8765/callback/extra'],
            'a shorter path'                        => ['http://127.0.0.1:8765/callbac'],
            'the path in another case'              => ['http://127.0.0.1:8765/Callback'],
            'a trailing slash'                      => ['http://127.0.0.1:8765/callback/'],
            'no path'                               => ['http://127.0.0.1:8765'],
            'a path that only resolves to it'       => ['http://127.0.0.1:8765/x/../callback'],
            'an added query'                        => ['http://127.0.0.1:8765/callback?x=1'],
            'an added fragment'                     => ['http://127.0.0.1:8765/callback#x'],
            'a loopback host that is not listed'    => ['http://[::1]:8765/callback'],
            'https on the listed address'           => ['https://127.0.0.1:8765/callback'],
            'https on the listed address, no port'  => ['https://127.0.0.1/callback'],
            'a custom scheme on the listed address' => ['com.example.app://127.0.0.1:8765/callback'],
            'another host on the same port'         => ['http://attacker.example:8765/callback'],
            'another host over https'               => ['https://attacker.example/callback'],
            'no redirect_uri'                       => [''],
        ];
    }

    /** @dataProvider registered_and_requested_that_must_not_match */
    public function test_a_port_difference_anywhere_but_a_loopback_address_is_refused(string $registered, string $requested): void
    {
        $client = $this->register($registered);

        $this->assert_refused_at_every_door((string) $client['client_id'], $requested);
    }

    /** @return array<string, array{string, string}> */
    public static function registered_and_requested_that_must_not_match(): array
    {
        return [
            'https, a port is added'                 => ['https://app.example.com/cb', 'https://app.example.com:8443/cb'],
            'https, the default port is spelled out' => ['https://app.example.com/cb', 'https://app.example.com:443/cb'],
            'https, the port is left out'            => ['https://app.example.com:8443/cb', 'https://app.example.com/cb'],
            'https, the port changes'                => ['https://app.example.com:8443/cb', 'https://app.example.com:9443/cb'],
            'https on a loopback address'            => ['https://127.0.0.1/callback', 'https://127.0.0.1:8765/callback'],
            'https on localhost'                     => ['https://localhost/callback', 'https://localhost:8765/callback'],
            'a custom scheme on a loopback address'  => ['com.example.app://127.0.0.1/callback', 'com.example.app://127.0.0.1:8765/callback'],
            'localhost for a registered 127.0.0.1'   => ['http://127.0.0.1/callback', 'http://localhost:8765/callback'],
            '127.0.0.1 for a registered localhost'   => ['http://localhost/callback', 'http://127.0.0.1:8765/callback'],
            '::1 for a registered 127.0.0.1'         => ['http://127.0.0.1/callback', 'http://[::1]:8765/callback'],
            'another port and another path'          => ['http://127.0.0.1:3000/callback', 'http://127.0.0.1:8765/other'],
            'another port and a dropped query'       => ['http://127.0.0.1/callback?source=app', 'http://127.0.0.1:8765/callback'],
        ];
    }

    /**
     * The port rule must never let the browser be sent to another host, and
     * only a real port counts as one. PHP's URL parser reads several of
     * these as host 127.0.0.1 or as port 8765 (the backslash form, "8765x",
     * "+8765", " 8765", "08765"); a browser does not, so a rule built on
     * the parser would accept them.
     *
     * @dataProvider not_the_same_loopback_address
     */
    public function test_the_port_rule_never_admits_another_host_or_a_malformed_port(string $redirect_uri): void
    {
        $this->assert_refused_at_every_door(self::APP, $redirect_uri);
    }

    /** @return array<string, array{string}> Against a document that lists /callback on localhost and 127.0.0.1. */
    public static function not_the_same_loopback_address(): array
    {
        return [
            'the loopback address as userinfo'       => ['http://127.0.0.1:8765@attacker.example/callback'],
            'localhost as userinfo'                  => ['http://localhost:8765@attacker.example/callback'],
            'another host as userinfo'               => ['http://attacker.example@127.0.0.1:8765/callback'],
            'another host before a backslash'        => ['http://attacker.example\\@127.0.0.1:8765/callback'],
            'another host after a backslash'         => ['http://127.0.0.1:8765\\@attacker.example/callback'],
            'a user and a password'                  => ['http://user:pw@127.0.0.1:8765/callback'],
            'a host that starts with 127.0.0.1'      => ['http://127.0.0.1.attacker.example:8765/callback'],
            'a host that starts with localhost'      => ['http://localhost.attacker.example:8765/callback'],
            'a host after the port'                  => ['http://127.0.0.1:8765.attacker.example/callback'],
            'another address in 127.0.0.0/8'         => ['http://127.0.0.2:8765/callback'],
            'the short form of 127.0.0.1'            => ['http://127.1:8765/callback'],
            '127.0.0.1 as one number'                => ['http://2130706433:8765/callback'],
            '127.0.0.1 in hexadecimal'               => ['http://0x7f.0.0.1:8765/callback'],
            'the unspecified address'                => ['http://0.0.0.0:8765/callback'],
            'localhost with a trailing dot'          => ['http://localhost.:8765/callback'],
            'the mapped IPv6 form of 127.0.0.1'      => ['http://[::ffff:127.0.0.1]:8765/callback'],
            'the long form of ::1'                   => ['http://[0:0:0:0:0:0:0:1]:8765/callback'],
            'an empty port'                          => ['http://127.0.0.1:/callback'],
            'port 0'                                 => ['http://127.0.0.1:0/callback'],
            'port 65536'                             => ['http://127.0.0.1:65536/callback'],
            'a six digit port'                       => ['http://127.0.0.1:123456/callback'],
            'a port with a leading zero'             => ['http://127.0.0.1:08765/callback'],
            'a port followed by a letter'            => ['http://127.0.0.1:8765x/callback'],
            'a signed port'                          => ['http://127.0.0.1:+8765/callback'],
            'a negative port'                        => ['http://127.0.0.1:-8765/callback'],
            'a port after a space'                   => ['http://127.0.0.1: 8765/callback'],
            'two ports'                              => ['http://127.0.0.1:8765:9/callback'],
            'a port in full-width digits'            => ["http://127.0.0.1:\u{FF18}\u{FF17}\u{FF16}\u{FF15}/callback"],
            'a tab inside the port'                  => ["http://127.0.0.1:87\t65/callback"],
            'the scheme in upper case'               => ['HTTP://127.0.0.1:8765/callback'],
            'the host in upper case'                 => ['http://LOCALHOST:8765/callback'],
            'a trailing newline'                     => ["http://127.0.0.1:8765/callback\n"],
            'a trailing space'                       => ['http://127.0.0.1:8765/callback '],
            'a leading space'                        => [' http://127.0.0.1:8765/callback'],
            'a trailing NUL byte'                    => ["http://127.0.0.1:8765/callback\0"],
            'backslashes for slashes'                => ['http:\\\\127.0.0.1:8765\\callback'],
            'no scheme'                              => ['//127.0.0.1:8765/callback'],
            'no scheme and no slashes'               => ['127.0.0.1:8765/callback'],
        ];
    }

    // The token exchange: RFC 6749 section 4.1.3, the redirect_uri must be
    // the one the code was issued for.

    public function test_the_token_endpoint_takes_only_the_redirect_uri_the_code_was_issued_for(): void
    {
        $others = [
            'the registered address, without the port' => 'http://127.0.0.1/callback',
            'another port'                             => 'http://127.0.0.1:9999/callback',
            'the other listed host on that port'       => 'http://localhost:8765/callback',
        ];
        foreach ($others as $what => $other) {
            // A refused exchange spends the code, so each attempt has its own.
            $response = $this->token(self::APP, $this->allowed_code(self::APP, self::REPORTED), $other);

            $this->assertSame(400, $response->get_status(), "The token endpoint accepted {$what}.");
            $this->assertSame('invalid_grant', $response->get_data()['error'] ?? null);
        }

        $response = $this->token(self::APP, $this->allowed_code(self::APP, self::REPORTED), self::REPORTED);

        $this->assertSame(200, $response->get_status(), self::outcome($response));
    }
}
