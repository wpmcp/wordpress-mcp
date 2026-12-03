<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Auth;

use WPMCP\Admin\Connection_Page;
use WPMCP\Auth\Authorization_Grant;
use WPMCP\Auth\Bearer_Auth;
use WPMCP\Auth\Client_Access;
use WPMCP\Auth\Client_Metadata_Document;
use WPMCP\Auth\Client_Store;
use WPMCP\Auth\Code_Store;
use WPMCP\Auth\Mcp_Resource;
use WPMCP\Auth\Oauth_Gc;
use WPMCP\Auth\Refresh_Token_Store;
use WPMCP\Auth\Token_Store;
use WPMCP\Gateway\Gateway_Credential;
use WPMCP\Governance\Governance_Audit_Log;

/**
 * Issue #1349: after Revoke, Block or Forget on the Connection screen, the
 * app's next MCP call got a plain 401 that did not say what happened, and a
 * refresh after Revoke answered "Client authentication failed.".
 *
 * The 2.0.3 explanation (issue #1291) was built from the stored token row,
 * and the three buttons delete exactly those rows. Every test here presents
 * the tokens the app held BEFORE the click, the way the tester did, and no
 * token is minted after it:
 *
 *  - the app connects through the real grant (authorize, then the token
 *    route), as a dynamically registered client or with a client metadata
 *    document served by a fake transport;
 *  - the click is the Connection screen's own handler with a real nonce;
 *  - the MCP call is served by WP_REST_Server::serve_request() on the mounted
 *    /mcp/wpmcp-server route, so the bearer token is resolved by
 *    determine_current_user, refused by rest_authentication_errors and
 *    answered with the body and WWW-Authenticate header an app receives;
 *  - the refresh is a POST to the mounted token route.
 *
 * What the site keeps to recognise a cut-off token (the notes of
 * \WPMCP\Auth\Cut_Off_Tokens) is read here only by its option name, so
 * these tests pin what is stored and what it answers, never how.
 */
class CutOffAfterClickTest extends \WP_UnitTestCase
{
    private const VERIFIER      = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE     = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const REDIRECT      = 'https://example.com/cb';
    private const CIMD_ID       = 'https://client.example.com/oauth/client-metadata.json';
    private const OTHER_CIMD_ID = 'https://other.example.com/oauth/client-metadata.json';
    private const CIMD_REDIRECT = 'http://127.0.0.1:3000/callback';

    private const CONNECTION = 'http://example.org/wp-admin/admin.php?page=wpmcp-connection';
    private const MCP_URL    = 'http://example.org/wp-json/mcp/wpmcp-server';
    private const REMOVED    = 'This connection was removed on Test Blog (http://example.org). In your AI app, remove the WPMCP server and add it again with this address: http://example.org/wp-json/mcp/wpmcp-server. A site admin approves it here: http://example.org/wp-admin/admin.php?page=wpmcp-connection.';
    private const BLOCKED    = 'A site administrator blocked this app on Test Blog. They can unblock it here: http://example.org/wp-admin/admin.php?page=wpmcp-connection.';

    /** The body the tester got, and what an unknown token must keep getting. */
    private const PLAIN_BODY = ['code' => 'rest_forbidden', 'message' => 'Sorry, you are not allowed to do that.', 'data' => ['status' => 401]];

    private const CLIENT_AUTH_FAILED = ['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'];
    private const FLAT_INVALID_GRANT = ['error' => 'invalid_grant', 'error_description' => 'The provided authorization grant is invalid, expired, or does not match.'];

    /** Where the site remembers which tokens a click cut off. */
    private const NOTES = 'wpmcp_oauth_cut_off_tokens';

    /** The most cut-off tokens a site remembers, and the longest it remembers one. */
    private const MAX_NOTES   = 200;
    private const MAX_SECONDS = 30 * DAY_IN_SECONDS;

    /** @var array<string, mixed> */
    private array $server_before = [];

    private ?\Spy_REST_Server $server = null;

    /** The OAuth stores' clock, when a test moves it. */
    private int $now = 0;

    /** The subsite the multisite test creates, deleted in tearDown(). */
    private int $created_blog = 0;

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->reset();
        Oauth_Gc::reset_throttle();
        add_filter('wpmcp_oauth_enabled', '__return_true');
        add_filter('pre_http_request', [$this, 'serve_metadata_document'], 10, 3);
        add_filter('wpmcp_remote_host_addresses', [$this, 'public_addresses'], 10, 2);
        foreach (['REQUEST_METHOD', 'REQUEST_URI', 'HTTP_AUTHORIZATION', 'HTTP_ACCEPT', 'CONTENT_TYPE'] as $key) {
            $this->server_before[ $key ] = $_SERVER[ $key ] ?? null;
        }
    }

    protected function tearDown(): void
    {
        $this->reset();
        Token_Store::set_clock_override(null);
        Refresh_Token_Store::set_clock_override(null);
        foreach ($this->server_before as $key => $value) {
            if (null === $value) {
                unset($_SERVER[ $key ]);
            } else {
                $_SERVER[ $key ] = $value;
            }
        }
        unset($GLOBALS['HTTP_RAW_POST_DATA']);
        $GLOBALS['wp_rest_server'] = null;
        $this->server              = null;
        Bearer_Auth::reset_for_tests();
        wp_set_current_user(0);
        $_GET  = [];
        $_POST = [];
        parent::tearDown();

        // As in RevokedClientTokenTest: the new site's row outlives the
        // rollback above, so it is deleted after it.
        if ($this->created_blog > 0) {
            wp_delete_site($this->created_blog);
            $this->created_blog = 0;
            self::commit_transaction();
        }
    }

    private function reset(): void
    {
        $options = [
            Client_Store::OPTION,
            Code_Store::OPTION,
            Token_Store::OPTION,
            Refresh_Token_Store::OPTION,
            Client_Access::OPTION,
            Client_Metadata_Document::REGISTRY_OPTION,
            Client_Metadata_Document::APPROVAL_OPTION,
            Gateway_Credential::OPTION,
            Governance_Audit_Log::OPTION,
            self::NOTES,
        ];
        foreach ($options as $option) {
            delete_option($option);
        }
        Client_Metadata_Document::flush_cache(self::CIMD_ID);
        Client_Metadata_Document::flush_cache(self::OTHER_CIMD_ID);
    }

    /** The client metadata document behind whatever URL the site fetches. */
    public function serve_metadata_document($pre, array $args, string $url): array
    {
        return [
            'headers'  => ['content-type' => 'application/json'],
            'body'     => (string) wp_json_encode([
                'client_id'                  => $url,
                'client_name'                => 'Example MCP Client',
                'redirect_uris'              => [self::CIMD_REDIRECT],
                'grant_types'                => ['authorization_code', 'refresh_token'],
                'response_types'             => ['code'],
                'token_endpoint_auth_method' => 'none',
            ]),
            'response' => ['code' => 200, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    /** @return string[] */
    public function public_addresses($addresses, string $host): array
    {
        return ['93.184.216.34'];
    }

    private function admin(): int
    {
        return self::factory()->user->create(['role' => 'administrator']);
    }

    /** Move the OAuth stores' clock, so a test can let tokens age. */
    private function clock_at(int $now): void
    {
        $this->now = $now;
        $clock     = fn (): int => $this->now;
        Token_Store::set_clock_override($clock);
        Refresh_Token_Store::set_clock_override($clock);
    }

    /** The REST server with the MCP route and the OAuth routes mounted, as a request has it. */
    private function server(): \Spy_REST_Server
    {
        global $wp_rest_server;

        if (null !== $this->server) {
            return $this->server;
        }

        // Same re-initialisation McpTransportMountedTest documents.
        $adapter    = \WP\MCP\Core\McpAdapter::instance();
        $reflection = new \ReflectionClass($adapter);
        if ($reflection->hasProperty('servers')) {
            $reflection->getProperty('servers')->setValue($adapter, []);
        }
        if ($reflection->hasProperty('initialized')) {
            $reflection->getProperty('initialized')->setValue(null, false);
        }
        add_action('rest_api_init', [$adapter, 'init'], 15);

        $wp_rest_server = new \Spy_REST_Server();
        do_action('rest_api_init', $wp_rest_server);
        $this->server = $wp_rest_server;

        return $this->server;
    }

    /**
     * POST to the token route, as an app does.
     *
     * @param array<string, string> $params
     */
    private function token(array $params): \WP_REST_Response
    {
        wp_set_current_user(0);
        $request = new \WP_REST_Request('POST', '/wpmcp/v1/oauth/token');
        $request->set_body_params($params);

        return $this->server()->dispatch($request);
    }

    /**
     * A refresh with $refresh_token for $client_id (and its secret, for a
     * registered client).
     */
    private function refresh(string $refresh_token, string $client_id, string $client_secret = ''): \WP_REST_Response
    {
        $params = ['grant_type' => 'refresh_token', 'refresh_token' => $refresh_token, 'client_id' => $client_id];
        if ('' !== $client_secret) {
            $params['client_secret'] = $client_secret;
        }

        return $this->token($params);
    }

    /**
     * An app from dynamic registration, approved by $user, with its first
     * token pair from the token route.
     *
     * @return array{client_id: string, client_secret: string, access_token: string, refresh_token: string}
     */
    private function connect_registered(int $user): array
    {
        $client = Client_Store::create(['Assistant'], [self::REDIRECT]);
        $tokens = $this->sign_in($user, (string) $client['client_id'], self::REDIRECT, (string) $client['client_secret']);

        return ['client_id' => (string) $client['client_id'], 'client_secret' => (string) $client['client_secret']] + $tokens;
    }

    /**
     * An app known by its client metadata document, approved by $user, with
     * a token pair from the token route.
     *
     * @return array{client_id: string, access_token: string, refresh_token: string}
     */
    private function connect_metadata(int $user, string $client_id = self::CIMD_ID): array
    {
        return ['client_id' => $client_id] + $this->sign_in($user, $client_id, self::CIMD_REDIRECT, '');
    }

    /**
     * $user approves the client and the app redeems the code.
     *
     * @return array{access_token: string, refresh_token: string}
     */
    private function sign_in(int $user, string $client_id, string $redirect, string $client_secret): array
    {
        wp_set_current_user($user);
        $grant = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect,
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'mcp',
        ]);
        wp_set_current_user(0);
        $this->assertIsArray($grant, is_wp_error($grant) ? $grant->get_error_message() : '');

        $params = [
            'grant_type'    => 'authorization_code',
            'code'          => (string) $grant['code'],
            'redirect_uri'  => $redirect,
            'client_id'     => $client_id,
            'code_verifier' => self::VERIFIER,
        ];
        if ('' !== $client_secret) {
            $params['client_secret'] = $client_secret;
        }
        $response = $this->token($params);
        $tokens   = (array) $response->get_data();
        $this->assertSame(200, $response->get_status(), (string) wp_json_encode($tokens));

        return ['access_token' => (string) $tokens['access_token'], 'refresh_token' => (string) $tokens['refresh_token']];
    }

    /** $admin clicks a button on the Connections tab. */
    private function click(int $admin, string $action, string $client_id): void
    {
        wp_set_current_user($admin);
        $result = (new Connection_Page())->handle_request([
            'wpmcp_connection_action' => $action,
            '_wpnonce'                => wp_create_nonce(Connection_Page::NONCE_ACTION),
            'client_id'               => $client_id,
        ]);
        wp_set_current_user(0);

        $this->assertSame(['action' => $action, 'client_id' => $client_id], $result, 'the click went through');
    }

    /**
     * An MCP initialize request carrying "Authorization: Bearer $bearer",
     * served the way WordPress serves a REST request.
     *
     * @return array{status: int, body: array<string, mixed>, challenge: ?string, user: int}
     */
    private function mcp_call(string $bearer): array
    {
        $server               = $this->server();
        $server->sent_headers = [];
        $server->sent_body    = '';
        $server->status       = null;

        $_SERVER['REQUEST_METHOD']     = 'POST';
        $_SERVER['REQUEST_URI']        = (string) wp_parse_url(Mcp_Resource::canonical(), PHP_URL_PATH);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
        $_SERVER['HTTP_ACCEPT']        = 'application/json, text/event-stream';
        $_SERVER['CONTENT_TYPE']       = 'application/json';
        $GLOBALS['HTTP_RAW_POST_DATA'] = (string) wp_json_encode([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'method'  => 'initialize',
            'params'  => ['protocolVersion' => '2025-11-25', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'tester', 'version' => '1.0']],
        ]);
        Bearer_Auth::reset_for_tests();
        wp_set_current_user(0);

        // The MCP adapter writes every request it refuses to the PHP error
        // log; that is expected here, so it is kept out of the run's output.
        $error_log = ini_set('error_log', '/dev/null');
        try {
            $server->serve_request(Mcp_Resource::route());
        } finally {
            ini_set('error_log', is_string($error_log) ? $error_log : '');
        }

        $user = get_current_user_id();
        wp_set_current_user(0);
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $body      = json_decode((string) $server->sent_body, true);
        $challenge = $server->sent_headers['WWW-Authenticate'] ?? null;

        return [
            'status'    => (int) $server->status,
            'body'      => is_array($body) ? $body : [],
            'challenge' => is_string($challenge) ? $challenge : null,
            'user'      => $user,
        ];
    }

    /** @param array{status: int, body: array<string, mixed>, challenge: ?string, user: int} $answer */
    private function assert_works(array $answer, int $user, string $why): void
    {
        $this->assertSame(200, $answer['status'], $why . ': ' . wp_json_encode($answer['body']));
        $this->assertArrayHasKey('result', $answer['body'], $why);
        $this->assertSame($user, $answer['user'], $why);
    }

    /**
     * The 401 that says what happened and where to fix it.
     *
     * @param array{status: int, body: array<string, mixed>, challenge: ?string, user: int} $answer
     */
    private function assert_explained(array $answer, string $message, string $connection = self::CONNECTION, string $mcp = self::MCP_URL): void
    {
        $this->assertSame(401, $answer['status']);
        $this->assertSame('invalid_token', $answer['body']['code'] ?? null, (string) wp_json_encode($answer['body']));
        $this->assertSame($message, $answer['body']['message'] ?? null);
        $this->assertSame(['status' => 401, 'connection_url' => $connection, 'mcp_url' => $mcp], $answer['body']['data'] ?? null);
        $this->assertSame(
            sprintf('Bearer error="invalid_token", error_description="%s", resource_metadata="%s"', $message, Mcp_Resource::metadata_url()),
            $answer['challenge']
        );
        $this->assertSame(0, $answer['user'], 'a cut-off token signs nobody in');
    }

    /**
     * The 401 an unknown token gets: nothing about the site or the app.
     *
     * @param array{status: int, body: array<string, mixed>, challenge: ?string, user: int} $answer
     */
    private function assert_plain(array $answer, string $why = ''): void
    {
        $this->assertSame(401, $answer['status'], $why);
        $this->assertSame(self::PLAIN_BODY, $answer['body'], $why);
        $this->assertSame('Bearer resource_metadata="' . Mcp_Resource::metadata_url() . '"', $answer['challenge'], $why);
        $this->assertSame(0, $answer['user'], $why);
    }

    private function assert_refresh_explained(\WP_REST_Response $response, string $message, string $why = ''): void
    {
        $this->assertSame(
            ['error' => 'invalid_grant', 'error_description' => $message, 'connection_url' => self::CONNECTION, 'mcp_url' => self::MCP_URL],
            $response->get_data(),
            $why
        );
        $this->assertSame(400, $response->get_status(), $why);
    }

    /** @param array<string, string> $body */
    private function assert_refresh_answers(array $body, \WP_REST_Response $response, string $why = ''): void
    {
        $this->assertSame($body, $response->get_data(), $why);
        $this->assertSame(400, $response->get_status(), $why);
    }

    /** @return array<mixed> */
    private function notes(): array
    {
        $stored = get_option(self::NOTES, []);

        return is_array($stored) ? $stored : [];
    }

    // Acceptance criteria 1 and 4: the MCP call after each click.

    public function test_revoke_click_on_a_registered_client_explains_the_401(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        // As on a real site, refused requests reached it before anything
        // was ever cut off, so "nothing remembered" is already cached.
        $this->assert_works($this->mcp_call($app['access_token']), $admin, 'the app works before the click');
        $this->assert_plain($this->mcp_call('at_' . bin2hex(random_bytes(32))));
        $this->assertFalse(get_option(self::NOTES, false), 'nothing is remembered before anything is cut off');

        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->assert_explained($this->mcp_call($app['access_token']), self::REMOVED);
        $this->assertNull(Token_Store::validate($app['access_token']));
        $this->assertNull(Client_Store::get($app['client_id']), 'the registration is gone');
    }

    public function test_block_click_on_a_metadata_client_explains_the_401(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_metadata($admin);
        $this->assert_works($this->mcp_call($app['access_token']), $admin, 'the app works before the click');

        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);

        $this->assert_explained($this->mcp_call($app['access_token']), self::BLOCKED);
        $this->assertSame('denied', Client_Metadata_Document::status(self::CIMD_ID));
        $this->assertNull(Token_Store::validate($app['access_token']));
    }

    public function test_forget_click_on_a_metadata_client_explains_the_401(): void
    {
        // The tester's step 4: Block, Approve, connect again, Forget.
        $admin = $this->admin();
        $first = $this->connect_metadata($admin);
        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);
        $this->click($admin, 'oauth_client_approve', self::CIMD_ID);
        $second = $this->connect_metadata($admin);
        $this->assert_works($this->mcp_call($second['access_token']), $admin, 'the app works again after Approve');

        $this->click($admin, 'oauth_client_forget', self::CIMD_ID);

        $this->assert_explained($this->mcp_call($second['access_token']), self::REMOVED);
        $this->assert_explained($this->mcp_call($first['access_token']), self::REMOVED);
        $this->assertSame('', Client_Metadata_Document::status(self::CIMD_ID), 'the site no longer knows the app');
        $this->assertNull(Token_Store::validate($first['access_token']));
        $this->assertNull(Token_Store::validate($second['access_token']));
    }

    public function test_revoke_click_on_a_forgotten_metadata_client_with_live_tokens_explains_the_401(): void
    {
        // The state an older Forget left behind (issue #1276): the registry
        // entry gone, the tokens still stored. Such a row shows Revoke.
        $admin = $this->admin();
        $app   = $this->connect_metadata($admin);
        delete_option(Client_Metadata_Document::REGISTRY_OPTION);

        $this->click($admin, 'oauth_client_revoke', self::CIMD_ID);

        $this->assert_explained($this->mcp_call($app['access_token']), self::REMOVED);
    }

    public function test_a_second_click_keeps_what_the_first_one_left(): void
    {
        $admin      = $this->admin();
        $registered = $this->connect_registered($admin);
        $metadata   = $this->connect_metadata($admin);

        $this->click($admin, 'oauth_client_revoke', $registered['client_id']);
        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);

        $this->assert_explained($this->mcp_call($registered['access_token']), self::REMOVED);
        $this->assert_explained($this->mcp_call($metadata['access_token']), self::BLOCKED);
        $this->assert_refresh_explained($this->refresh($registered['refresh_token'], $registered['client_id'], $registered['client_secret']), self::REMOVED);
    }

    // Acceptance criterion 2: the refresh after each click.

    public function test_refresh_after_the_revoke_click_says_the_connection_was_removed(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        // A refused refresh reached the site before the click.
        $this->assert_refresh_answers(self::FLAT_INVALID_GRANT, $this->refresh('rt_' . bin2hex(random_bytes(32)), $app['client_id'], $app['client_secret']));
        $this->assertFalse(get_option(self::NOTES, false), 'nothing is remembered before anything is cut off');

        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->assert_refresh_explained($this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), self::REMOVED);
        $this->assert_refresh_explained($this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), self::REMOVED, 'asking again gets the same answer');
        $this->assertFalse(Refresh_Token_Store::has_tokens_for_client($app['client_id']), 'no refresh token was minted');
        $this->assertFalse(Token_Store::has_tokens_for_client($app['client_id']), 'no access token was minted');
    }

    public function test_refresh_after_the_block_and_forget_clicks_keeps_the_message(): void
    {
        $admin   = $this->admin();
        $blocked = $this->connect_metadata($admin);
        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);
        $this->assert_refresh_explained($this->refresh($blocked['refresh_token'], self::CIMD_ID), self::BLOCKED);

        $forgotten = $this->connect_metadata($admin, self::OTHER_CIMD_ID);
        $this->click($admin, 'oauth_client_forget', self::OTHER_CIMD_ID);
        $this->assert_refresh_explained($this->refresh($forgotten['refresh_token'], self::OTHER_CIMD_ID), self::REMOVED);
    }

    public function test_refresh_after_block_and_forget_says_so_while_metadata_clients_are_switched_off(): void
    {
        // With wpmcp_oauth_cimd_enabled off a URL client_id alone says
        // nothing, so these answers rest on the old refresh token.
        $admin     = $this->admin();
        $blocked   = $this->connect_metadata($admin);
        $forgotten = $this->connect_metadata($admin, self::OTHER_CIMD_ID);
        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);
        $this->click($admin, 'oauth_client_forget', self::OTHER_CIMD_ID);

        add_filter('wpmcp_oauth_cimd_enabled', '__return_false');

        $this->assert_refresh_explained($this->refresh($blocked['refresh_token'], self::CIMD_ID), self::BLOCKED);
        $this->assert_refresh_explained($this->refresh($forgotten['refresh_token'], self::OTHER_CIMD_ID), self::REMOVED);
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh('rt_' . bin2hex(random_bytes(32)), self::CIMD_ID), 'without its own token the blocked id learns nothing');
    }

    // Acceptance criterion 3: an unknown token or made-up client ID.

    public function test_an_unknown_access_token_still_gets_the_plain_401(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);
        $this->assert_explained($this->mcp_call($app['access_token']), self::REMOVED);
        $remembered = get_option(self::NOTES);

        $one_off     = $app['access_token'];
        $one_off[-1] = '0' === $one_off[-1] ? '1' : '0';

        $this->assert_plain($this->mcp_call('at_' . bin2hex(random_bytes(32))), 'a token nobody was issued');
        $this->assert_plain($this->mcp_call('at_not_a_token'), 'garbage');
        $this->assert_plain($this->mcp_call($one_off), 'the cut-off token with one character changed');
        $this->assert_plain($this->mcp_call($app['refresh_token']), 'the cut-off refresh token sent as a bearer token');
        $this->assert_plain($this->mcp_call(hash('sha256', $app['access_token'])), 'the key the token was stored under');

        $this->assertSame($remembered, get_option(self::NOTES), 'a refused request writes nothing');
    }

    public function test_a_made_up_client_id_still_fails_client_authentication_on_refresh(): void
    {
        $admin = $this->admin();
        $a     = $this->connect_registered($admin);
        $b     = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $a['client_id']);
        $this->click($admin, 'oauth_client_revoke', $b['client_id']);
        $this->assert_refresh_explained($this->refresh($a['refresh_token'], $a['client_id'], $a['client_secret']), self::REMOVED);

        $made_up = 'rt_' . bin2hex(random_bytes(32));
        $cases   = [
            'a made-up client id with a made-up token'           => $this->refresh($made_up, 'client_made_up', 'x'),
            'a made-up client id with a real cut-off token'      => $this->refresh($a['refresh_token'], 'client_made_up', 'x'),
            'a revoked client id with a made-up token'           => $this->refresh($made_up, $a['client_id'], $a['client_secret']),
            'a revoked client id with its old ACCESS token'      => $this->refresh($a['access_token'], $a['client_id'], $a['client_secret']),
            'a revoked client id with another client\'s token'   => $this->refresh($a['refresh_token'], $b['client_id'], $b['client_secret']),
            'a revoked client id with no token at all'           => $this->refresh('', $a['client_id'], $a['client_secret']),
            'no client id with a real cut-off token'             => $this->refresh($a['refresh_token'], ''),
        ];
        foreach ($cases as $why => $response) {
            $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $response, $why);
        }
    }

    public function test_a_url_shaped_client_id_the_site_never_saw_keeps_its_2_0_3_answer(): void
    {
        // Not changed by issue #1349, pinned so it cannot change by
        // accident: since 2.0.3 (issue #1291, owner decision) a refresh
        // under a URL-shaped client_id the site does not know is told the
        // connection was removed, token or no token. It names only what the
        // site already publishes (its name, MCP address and Connection page).
        $never_seen = 'https://never-seen.example.com/oauth/client-metadata.json';

        $this->assert_refresh_explained($this->refresh('rt_' . bin2hex(random_bytes(32)), $never_seen), self::REMOVED);
        $this->assertFalse(get_option(self::NOTES, false), 'and nothing is remembered for it');
    }

    // What the site remembers is not a credential.

    public function test_an_unblocked_app_gets_plain_answers_for_its_old_tokens(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_metadata($admin);
        $this->click($admin, 'oauth_client_deny', self::CIMD_ID);
        $this->assert_explained($this->mcp_call($app['access_token']), self::BLOCKED);

        $this->click($admin, 'oauth_client_approve', self::CIMD_ID);

        // The app is no longer blocked, so saying so would be wrong; the old
        // tokens are simply dead and the app signs in again.
        $this->assert_plain($this->mcp_call($app['access_token']), 'the old access token after Approve');
        $this->assertNull(Token_Store::validate($app['access_token']));
        $this->assert_refresh_answers(self::FLAT_INVALID_GRANT, $this->refresh($app['refresh_token'], self::CIMD_ID), 'the old refresh token after Approve');
        $this->assertFalse(Token_Store::has_tokens_for_client(self::CIMD_ID), 'nothing was minted from an old token');
        $this->assertFalse(Refresh_Token_Store::has_tokens_for_client(self::CIMD_ID), 'nothing was minted from an old token');
    }

    public function test_a_forgotten_app_that_signs_in_again_gets_plain_answers_for_its_old_tokens(): void
    {
        $admin = $this->admin();
        $old   = $this->connect_metadata($admin);
        $this->click($admin, 'oauth_client_forget', self::CIMD_ID);
        $this->assert_explained($this->mcp_call($old['access_token']), self::REMOVED);

        $new = $this->connect_metadata($admin);

        $this->assert_works($this->mcp_call($new['access_token']), $admin, 'the new sign-in works');
        $this->assert_plain($this->mcp_call($old['access_token']), 'the old access token after signing in again');
        $this->assert_refresh_answers(self::FLAT_INVALID_GRANT, $this->refresh($old['refresh_token'], self::CIMD_ID), 'the old refresh token after signing in again');
        $this->assert_works($this->mcp_call($new['access_token']), $admin, 'presenting the old tokens did not hurt the new sign-in');
    }

    public function test_what_the_site_remembers_cannot_stand_in_for_a_token(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $notes = $this->notes();
        $this->assertCount(2, $notes, 'one access token and one refresh token were cut off');
        $this->assertArrayNotHasKey(self::NOTES, wp_load_alloptions(), 'not loaded on every request');

        $stored = (string) maybe_serialize($notes);
        foreach ([$app['access_token'], $app['refresh_token'], $app['client_secret']] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString(hash('sha256', $secret), $stored, 'not the key a token store or the client store uses');
        }
        $this->assertStringNotContainsString('user_id', $stored);
        $this->assertStringNotContainsString('scope', $stored);

        // Even written into the token stores, what is remembered opens nothing.
        update_option(Token_Store::OPTION, $notes);
        update_option(Refresh_Token_Store::OPTION, $notes);
        $this->assertNull(Token_Store::validate($app['access_token']));
        $this->assertSame(401, $this->mcp_call($app['access_token'])['status']);
        $this->assertSame(400, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret'])->get_status());
        foreach (array_keys($notes) as $key) {
            $this->assertSame(401, $this->mcp_call((string) $key)['status'], 'a remembered key is not a bearer token');
        }
    }

    public function test_a_working_connection_never_reads_what_the_site_remembers(): void
    {
        $admin   = $this->admin();
        $cut_off = $this->connect_registered($admin);
        $live    = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $cut_off['client_id']);

        $reads = 0;
        add_filter(
            'pre_option_' . self::NOTES,
            static function ($value) use (&$reads) {
                $reads++;

                return $value;
            }
        );

        $this->assert_works($this->mcp_call($live['access_token']), $admin, 'a working MCP call');
        $refreshed = $this->refresh($live['refresh_token'], $live['client_id'], $live['client_secret']);
        $this->assertSame(200, $refreshed->get_status(), 'a working refresh');
        $this->assert_plain($this->mcp_call('not-one-of-our-tokens'), 'a bearer value that is not shaped like our tokens');
        $this->assertSame(0, $reads, 'none of these looked at the cut-off tokens');

        $this->assert_explained($this->mcp_call($cut_off['access_token']), self::REMOVED);
        $this->assertSame(1, $reads, 'only a refused token shaped like ours is looked up, once');
    }

    public function test_a_damaged_store_reads_as_nothing_remembered(): void
    {
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);
        $other = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);
        $this->assert_explained($this->mcp_call($app['access_token']), self::REMOVED);
        $keys = array_keys($this->notes());

        // Whatever sits under the keys of the real cut-off tokens, the
        // answers fall back to the plain ones and nothing breaks.
        $damaged = [
            'not an array at all'         => 'garbage',
            'entries that are not arrays' => array_fill_keys($keys, 'x'),
            'entries of the wrong types'  => array_fill_keys($keys, ['client_id' => 7, 'expires_at' => 'never']),
            'entries that name no client' => array_fill_keys($keys, ['expires_at' => PHP_INT_MAX]),
            'entries that never end'      => array_fill_keys($keys, ['client_id' => $app['client_id']]),
        ];
        foreach ($damaged as $why => $value) {
            update_option(self::NOTES, $value, false);
            $this->assert_plain($this->mcp_call($app['access_token']), $why);
            $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), $why);
            $this->assert_works($this->mcp_call($other['access_token']), $admin, $why);
        }

        // The next click drops the damaged entries and is explained as usual.
        $this->click($admin, 'oauth_client_revoke', $other['client_id']);
        $this->assert_explained($this->mcp_call($other['access_token']), self::REMOVED);
        $this->assertCount(2, $this->notes(), 'only the two tokens of the second app are remembered');
    }

    // Bounded in lifetime and size.

    public function test_the_explanation_ends_when_the_access_token_would_have_expired(): void
    {
        $issued = time();
        $this->clock_at($issued);
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        $this->clock_at($issued + 600);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->clock_at($issued + Token_Store::TTL_SECONDS - 1);
        $this->assert_explained($this->mcp_call($app['access_token']), self::REMOVED);

        $this->clock_at($issued + Token_Store::TTL_SECONDS + 1);
        $this->assert_plain($this->mcp_call($app['access_token']), 'an hour after it was issued the token is an expired token like any other');
    }

    public function test_the_explanation_ends_when_the_refresh_token_would_have_expired(): void
    {
        $issued = time();
        $this->clock_at($issued);
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        $this->clock_at($issued + DAY_IN_SECONDS);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->clock_at($issued + Refresh_Token_Store::TTL_SECONDS - 1);
        $this->assert_refresh_explained($this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), self::REMOVED);

        $this->clock_at($issued + Refresh_Token_Store::TTL_SECONDS + 1);
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']));
    }

    public function test_nothing_is_remembered_longer_than_thirty_days_whatever_the_refresh_lifetime(): void
    {
        add_filter('wpmcp_oauth_refresh_ttl', static fn (): int => 365 * DAY_IN_SECONDS);
        $issued = time();
        $this->clock_at($issued);
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        $clicked = $issued + DAY_IN_SECONDS;
        $this->clock_at($clicked);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->clock_at($clicked + self::MAX_SECONDS - 1);
        $this->assert_refresh_explained($this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), self::REMOVED);

        $this->clock_at($clicked + self::MAX_SECONDS + 1);
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']));
    }

    public function test_only_tokens_that_still_worked_are_remembered(): void
    {
        $start = time();
        $this->clock_at($start);
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        // Two refreshes, the first after the first access token expired.
        $this->clock_at($start + Token_Store::TTL_SECONDS + 60);
        $second = (array) $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret'])->get_data();
        $this->clock_at($start + Token_Store::TTL_SECONDS + 600);
        $third = (array) $this->refresh((string) ($second['refresh_token'] ?? ''), $app['client_id'], $app['client_secret'])->get_data();
        $this->assertArrayHasKey('access_token', $third, (string) wp_json_encode($third));

        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->assertCount(3, $this->notes(), 'two live access tokens and the one refresh token that could still be used');
        $this->assert_explained($this->mcp_call((string) $second['access_token']), self::REMOVED);
        $this->assert_explained($this->mcp_call((string) $third['access_token']), self::REMOVED);
        $this->assert_refresh_explained($this->refresh((string) $third['refresh_token'], $app['client_id'], $app['client_secret']), self::REMOVED);

        $this->assert_plain($this->mcp_call($app['access_token']), 'an access token that had expired before the click');
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']), 'a refresh token already used up');
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh((string) $second['refresh_token'], $app['client_id'], $app['client_secret']), 'a refresh token already used up');
    }

    public function test_an_app_whose_tokens_had_all_expired_leaves_nothing_behind(): void
    {
        $start = time();
        $this->clock_at($start);
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);

        // The app went away; its registration is revoked two months later.
        $this->clock_at($start + 60 * DAY_IN_SECONDS);
        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->assertFalse(get_option(self::NOTES, false), 'there is nothing left to explain, so nothing is stored');
        $this->assert_plain($this->mcp_call($app['access_token']));
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']));
    }

    public function test_the_store_is_capped_and_drops_what_expires_soonest(): void
    {
        $start = time();
        $this->clock_at($start);
        $admin = $this->admin();
        $first = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $first['client_id']);
        $this->assertCount(2, $this->notes());

        // An app that kept minting access tokens, then gets revoked.
        $busy   = $this->connect_registered($admin);
        $latest = '';
        for ($i = 1; $i <= self::MAX_NOTES + 10; $i++) {
            $this->clock_at($start + $i);
            $latest = Token_Store::issue($busy['client_id'], $admin, 'mcp');
        }
        $this->click($admin, 'oauth_client_revoke', $busy['client_id']);

        $this->assertCount(self::MAX_NOTES, $this->notes(), 'never more than the cap');
        $this->assert_explained($this->mcp_call($latest), self::REMOVED);
        $this->assert_refresh_explained(
            $this->refresh($first['refresh_token'], $first['client_id'], $first['client_secret']),
            self::REMOVED,
            'the first app\'s refresh token outlives every access token, so its note is kept'
        );
        $this->assert_refresh_explained($this->refresh($busy['refresh_token'], $busy['client_id'], $busy['client_secret']), self::REMOVED);
        $this->assert_plain($this->mcp_call($first['access_token']), 'the note that would have expired first made room');
    }

    public function test_the_oauth_sweep_drops_what_has_expired(): void
    {
        $admin = $this->admin();
        $live  = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $live['client_id']);

        // A second app, connected and cut off 40 days ago.
        $this->clock_at(time() - 40 * DAY_IN_SECONDS);
        $old = $this->connect_registered($admin);
        $this->click($admin, 'oauth_client_revoke', $old['client_id']);
        $this->assertCount(4, $this->notes());
        Token_Store::set_clock_override(null);
        Refresh_Token_Store::set_clock_override(null);

        $swept = Oauth_Gc::run();

        $this->assertSame(2, $swept['cut_off_tokens'] ?? null, 'the sweep reports what it dropped');
        $this->assertCount(2, $this->notes());
        $this->assert_explained($this->mcp_call($live['access_token']), self::REMOVED);
        $this->assertSame(0, Oauth_Gc::run()['cut_off_tokens'] ?? null, 'and it is idempotent');
    }

    // Acceptance criterion 4, the other way round: a click that is refused.

    public function test_a_refused_click_cuts_nothing_off_and_remembers_nothing(): void
    {
        $admin      = $this->admin();
        $registered = $this->connect_registered($admin);
        $metadata   = $this->connect_metadata($admin);
        $clicks     = ['oauth_client_revoke' => $registered['client_id'], 'oauth_client_deny' => self::CIMD_ID, 'oauth_client_forget' => self::CIMD_ID];

        foreach ($clicks as $action => $client_id) {
            wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
            $as_editor = (new Connection_Page())->handle_request(['wpmcp_connection_action' => $action, '_wpnonce' => wp_create_nonce(Connection_Page::NONCE_ACTION), 'client_id' => $client_id]);
            wp_set_current_user($admin);
            $bad_nonce = (new Connection_Page())->handle_request(['wpmcp_connection_action' => $action, '_wpnonce' => 'nope', 'client_id' => $client_id]);
            wp_set_current_user(0);

            $this->assertArrayHasKey('error', (array) $as_editor, $action);
            $this->assertArrayHasKey('error', (array) $bad_nonce, $action);
        }

        $this->assert_works($this->mcp_call($registered['access_token']), $admin, 'the registered app still works');
        $this->assert_works($this->mcp_call($metadata['access_token']), $admin, 'the metadata app still works');
        $this->assertFalse(get_option(self::NOTES, false), 'nothing was remembered');
    }

    public function test_a_failure_while_remembering_does_not_stop_the_click(): void
    {
        // Cutting the app off comes first. If the note cannot be written,
        // the click still ends every token; only the explanation is lost.
        $admin = $this->admin();
        $app   = $this->connect_registered($admin);
        add_action(
            'add_option',
            static function (string $option): void {
                if (self::NOTES === $option) {
                    throw new \RuntimeException('The options table refused the write.');
                }
            }
        );

        $this->click($admin, 'oauth_client_revoke', $app['client_id']);

        $this->assertNull(Client_Store::get($app['client_id']), 'the registration is gone');
        $this->assertFalse(Token_Store::has_tokens_for_client($app['client_id']), 'the access tokens are gone');
        $this->assertFalse(Refresh_Token_Store::has_tokens_for_client($app['client_id']), 'and so are the refresh tokens');
        $this->assert_plain($this->mcp_call($app['access_token']), 'the old access token is refused, without the explanation');
        $this->assert_refresh_answers(self::CLIENT_AUTH_FAILED, $this->refresh($app['refresh_token'], $app['client_id'], $app['client_secret']));
    }

    // Multisite: each site of a network remembers its own.

    public function test_a_subsite_explains_its_own_cut_off_tokens_only(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Needs a multisite network (the --multisite leg).');
        }
        // A plugin in the test install still hooks the old site-creation action.
        $this->setExpectedDeprecated('wpmu_new_blog');
        $blog               = self::factory()->blog->create(['domain' => 'example.org', 'path' => '/shop/']);
        $this->created_blog = (int) $blog;
        // Made on the main site, where every plugin of the test install has
        // its tables: the user, and the REST server with its routes.
        $admin = $this->admin();
        add_user_to_blog($blog, $admin, 'administrator');
        $this->server();

        switch_to_blog($blog);
        try {
            update_option('blogname', 'Shop');
            $app = $this->connect_metadata($admin);
            $this->click($admin, 'oauth_client_forget', self::CIMD_ID);

            $connection = 'http://example.org/shop/wp-admin/admin.php?page=wpmcp-connection';
            $mcp        = 'http://example.org/shop/wp-json/mcp/wpmcp-server';
            $this->assert_explained(
                $this->mcp_call($app['access_token']),
                'This connection was removed on Shop (http://example.org/shop). In your AI app, remove the WPMCP server and add it again with this address: ' . $mcp . '. A site admin approves it here: ' . $connection . '.',
                $connection,
                $mcp
            );
        } finally {
            restore_current_blog();
        }

        $this->assert_plain($this->mcp_call($app['access_token']), 'the main site knows nothing about the subsite\'s tokens');
        $this->assertFalse(get_option(self::NOTES, false), 'and remembers nothing itself');
    }
}
