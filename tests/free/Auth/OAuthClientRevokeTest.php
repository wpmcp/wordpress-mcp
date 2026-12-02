<?php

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
use WPMCP\Auth\Token_Grant;
use WPMCP\Auth\Token_Store;
use WPMCP\Gateway\Gateway_Credential;

/**
 * Issue #1276: every OAuth client the Connection screen lists can be cut off
 * from it.
 *
 * Before this, Approve, Block and Forget rendered only for clients known by a
 * client metadata document. A client from dynamic registration, and a
 * metadata client after Forget, showed "-" while its connection stayed live,
 * and Forget left the client's tokens working. Now Forget also ends the
 * client's tokens, and every other row with a live connection has Revoke,
 * which ends its access and refresh tokens (and, for a registered client,
 * its registration) on the next request.
 */
class OAuthClientRevokeTest extends \WP_UnitTestCase
{
    private const VERIFIER  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const CIMD_ID   = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

    private $original_request_uri;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reset();
        Oauth_Gc::reset_throttle();
        add_filter('wpmcp_oauth_enabled', '__return_true');
        $this->original_request_uri = $_SERVER['REQUEST_URI'] ?? null;
    }

    protected function tearDown(): void
    {
        $this->reset();
        remove_all_filters('wpmcp_oauth_enabled');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if (null === $this->original_request_uri) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->original_request_uri;
        }
        Bearer_Auth::reset_for_tests();
        wp_set_current_user(0);
        $_GET  = [];
        $_POST = [];
        parent::tearDown();
    }

    private function reset(): void
    {
        foreach ([Client_Store::OPTION, Code_Store::OPTION, Token_Store::OPTION, Refresh_Token_Store::OPTION, Client_Access::OPTION, Client_Metadata_Document::REGISTRY_OPTION, Gateway_Credential::OPTION] as $option) {
            delete_option($option);
        }
    }

    private function admin(): int
    {
        return self::factory()->user->create(['role' => 'administrator']);
    }

    /** Register a client through dynamic registration, approve it as $user and redeem the code. */
    private function connect_registered(int $user): array
    {
        $client = Client_Store::create(['Assistant'], ['https://example.com/cb']);
        wp_set_current_user($user);
        $grant = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'mcp',
        ]);
        $this->assertIsArray($grant, is_wp_error($grant) ? $grant->get_error_message() : '');

        $tokens = Token_Grant::exchange([
            'grant_type'    => 'authorization_code',
            'code'          => $grant['code'],
            'redirect_uri'  => 'https://example.com/cb',
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'code_verifier' => self::VERIFIER,
        ]);
        $this->assertIsArray($tokens, is_wp_error($tokens) ? $tokens->get_error_message() : '');
        wp_set_current_user(0);

        return ['client' => $client, 'tokens' => $tokens];
    }

    /** A metadata-document client with a live access and refresh token for $user. */
    private function connect_cimd(int $user): array
    {
        Client_Metadata_Document::admit(['client_id' => self::CIMD_ID, 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $chain = Refresh_Token_Store::new_chain_id();

        return [
            'access_token'  => Token_Store::issue(self::CIMD_ID, $user, 'mcp', $chain),
            'refresh_token' => Refresh_Token_Store::issue(self::CIMD_ID, $user, 'mcp', $chain),
        ];
    }

    /** The user an MCP request carrying $access_token authenticates as (0 when refused). */
    private function authenticates_as(string $access_token): int
    {
        Bearer_Auth::reset_for_tests();
        $_SERVER['REQUEST_URI']        = Mcp_Resource::relative_path();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $access_token;

        return (int) Bearer_Auth::resolve(0);
    }

    private function post(string $action, string $client_id): ?array
    {
        return (new Connection_Page())->handle_request([
            'wpmcp_connection_action' => $action,
            '_wpnonce'                => wp_create_nonce(Connection_Page::NONCE_ACTION),
            'client_id'               => $client_id,
        ]);
    }

    /** The Connections tab's OAuth client row for $client_id. */
    private function row(string $client_id): string
    {
        $_GET  = [];
        $_POST = [];
        set_current_screen('admin_page_' . Connection_Page::SLUG);
        ob_start();
        (new Connection_Page())->render();
        $html = (string) ob_get_clean();

        $found = preg_match('#<tr class="wpmcp-oauth-client">((?:(?!</tr>).)*?<code>' . preg_quote(esc_html($client_id), '#') . '</code>.*?)</tr>#s', $html, $match);

        return 1 === $found ? $match[1] : '';
    }

    public function test_a_registered_client_with_a_live_connection_shows_revoke(): void
    {
        $admin   = $this->admin();
        $session = $this->connect_registered($admin);

        wp_set_current_user($admin);
        $row = $this->row($session['client']['client_id']);

        $this->assertNotSame('', $row, 'the registered client is listed');
        $this->assertStringContainsString('value="oauth_client_revoke"', $row);
        $this->assertStringContainsString('value="' . esc_attr($session['client']['client_id']) . '"', $row);
    }

    public function test_revoking_a_registered_client_refuses_its_old_tokens(): void
    {
        $admin   = $this->admin();
        $session = $this->connect_registered($admin);
        $this->assertSame($admin, $this->authenticates_as($session['tokens']['access_token']), 'the token works before revoking');

        wp_set_current_user($admin);
        $result = $this->post('oauth_client_revoke', $session['client']['client_id']);
        $this->assertArrayNotHasKey('error', (array) $result);
        wp_set_current_user(0);

        $this->assertSame(0, $this->authenticates_as($session['tokens']['access_token']), 'the old access token no longer authenticates');
        $this->assertNull(Token_Store::validate($session['tokens']['access_token']));

        $refreshed = Token_Grant::exchange([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $session['tokens']['refresh_token'],
            'client_id'     => $session['client']['client_id'],
            'client_secret' => $session['client']['client_secret'],
        ]);
        $this->assertInstanceOf(\WP_Error::class, $refreshed, 'the old refresh token is refused');

        $this->assertNull(Client_Store::get($session['client']['client_id']), 'the registration is gone, so the client must register and be approved again');
        $this->assertNull(Client_Access::get($session['client']['client_id'], $admin));
        $this->assertSame([], Client_Access::connections());
    }

    public function test_revoke_requires_the_management_capability(): void
    {
        $admin   = $this->admin();
        $session = $this->connect_registered($admin);

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $result = $this->post('oauth_client_revoke', $session['client']['client_id']);

        $this->assertArrayHasKey('error', (array) $result);
        $this->assertNotNull(Token_Store::validate($session['tokens']['access_token']));
        $this->assertNotNull(Client_Store::get($session['client']['client_id']));
    }

    public function test_revoke_requires_a_valid_nonce(): void
    {
        $admin   = $this->admin();
        $session = $this->connect_registered($admin);

        wp_set_current_user($admin);
        $result = (new Connection_Page())->handle_request([
            'wpmcp_connection_action' => 'oauth_client_revoke',
            '_wpnonce'                => 'nope',
            'client_id'               => $session['client']['client_id'],
        ]);

        $this->assertArrayHasKey('error', (array) $result);
        $this->assertNotNull(Token_Store::validate($session['tokens']['access_token']));
    }

    public function test_revoke_cannot_tear_down_the_gateway_credential(): void
    {
        $admin      = $this->admin();
        $credential = Gateway_Credential::issue_for_user($admin);

        wp_set_current_user($admin);
        $result = $this->post('oauth_client_revoke', $credential['client_id']);

        $this->assertArrayHasKey('error', (array) $result);
        $this->assertTrue(Client_Store::is_protected($credential['client_id']));
        $this->assertTrue(Refresh_Token_Store::has_tokens_for_client($credential['client_id']), 'the gateway refresh token survives');
    }

    public function test_revoking_an_unknown_client_is_an_error(): void
    {
        wp_set_current_user($this->admin());

        $this->assertArrayHasKey('error', (array) $this->post('oauth_client_revoke', 'client_nobody'));
        $this->assertArrayHasKey('error', (array) $this->post('oauth_client_revoke', ''));
    }

    public function test_forget_on_a_metadata_client_ends_its_tokens(): void
    {
        $admin  = $this->admin();
        $tokens = $this->connect_cimd($admin);
        $this->assertSame($admin, $this->authenticates_as($tokens['access_token']));

        wp_set_current_user($admin);
        $result = $this->post('oauth_client_forget', self::CIMD_ID);
        $this->assertArrayNotHasKey('error', (array) $result);
        wp_set_current_user(0);

        $this->assertSame(0, $this->authenticates_as($tokens['access_token']));
        $this->assertFalse(Refresh_Token_Store::has_tokens_for_client(self::CIMD_ID));
        $this->assertSame([], Client_Access::connections(), 'no live connection is left behind the Forget');

        wp_set_current_user($admin);
        $this->assertSame('', $this->row(self::CIMD_ID), 'the row leaves the table');
    }

    public function test_a_metadata_client_forgotten_with_live_tokens_shows_revoke_that_ends_them(): void
    {
        // The state an earlier version's Forget left behind: the registry
        // entry gone, the client's tokens still live.
        $admin  = $this->admin();
        $tokens = $this->connect_cimd($admin);
        delete_option(Client_Metadata_Document::REGISTRY_OPTION);

        wp_set_current_user($admin);
        $row = $this->row(self::CIMD_ID);
        $this->assertStringContainsString('value="oauth_client_revoke"', $row);

        $result = $this->post('oauth_client_revoke', self::CIMD_ID);
        $this->assertArrayNotHasKey('error', (array) $result);
        wp_set_current_user(0);

        $this->assertSame(0, $this->authenticates_as($tokens['access_token']));
        $this->assertFalse(Refresh_Token_Store::has_tokens_for_client(self::CIMD_ID));
    }
}
