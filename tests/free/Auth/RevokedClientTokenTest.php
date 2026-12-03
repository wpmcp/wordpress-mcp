<?php

namespace WPMCP\Tests\Free\Auth;

use WPMCP\Auth\Authorization_Grant;
use WPMCP\Auth\Bearer_Auth;
use WPMCP\Auth\Client_Access;
use WPMCP\Auth\Client_Metadata_Document;
use WPMCP\Auth\Client_Store;
use WPMCP\Auth\Code_Store;
use WPMCP\Auth\Endpoints;
use WPMCP\Auth\Mcp_Resource;
use WPMCP\Auth\Oauth_Gc;
use WPMCP\Auth\Refresh_Token_Store;
use WPMCP\Auth\Token_Grant;
use WPMCP\Auth\Token_Store;
use WPMCP\Gateway\Gateway_Credential;
use WPMCP\Governance\Governance_Audit_Log;

/**
 * Issue #1291: a token refresh racing Revoke or Block must not leave the
 * client with a usable token.
 *
 * The token stores are rewritten whole without a lock, so a refresh that
 * authenticated the client just before an administrator clicked Revoke or
 * Block could write a fresh pair after the click removed the old ones. The
 * client's state is now checked when a token is used: an access token of a
 * revoked or blocked client is refused by Token_Store::validate(), and its
 * refresh token is refused at the token endpoint, so a token minted after
 * the click is dead on arrival.
 */
class RevokedClientTokenTest extends \WP_UnitTestCase
{
    private const VERIFIER  = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';
    private const CIMD_ID   = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
    private const CONNECTION = 'http://example.org/wp-admin/admin.php?page=wpmcp-connection';
    private const MCP_URL    = 'http://example.org/wp-json/mcp/wpmcp-server';
    private const REMOVED    = 'This connection was removed on Test Blog (http://example.org). In your AI app, remove the WPMCP server and add it again with this address: http://example.org/wp-json/mcp/wpmcp-server. A site admin approves it here: http://example.org/wp-admin/admin.php?page=wpmcp-connection.';
    private const BLOCKED    = 'A site administrator blocked this app on Test Blog. They can unblock it here: http://example.org/wp-admin/admin.php?page=wpmcp-connection.';
    private const PENDING    = 'A site administrator has to approve this app first, here: http://example.org/wp-admin/admin.php?page=wpmcp-connection.';

    private $original_request_uri;

    /** The subsite the multisite test creates, deleted in tearDown(). */
    private int $created_blog = 0;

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
        remove_all_filters('pre_update_option_' . Governance_Audit_Log::OPTION);
        remove_all_filters('wpmcp_oauth_cimd_require_approval');
        unset($_SERVER['HTTP_AUTHORIZATION']);
        if (null === $this->original_request_uri) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->original_request_uri;
        }
        Bearer_Auth::reset_for_tests();
        wp_set_current_user(0);
        parent::tearDown();

        // Something on the new site's setup commits mid-test, so its row
        // outlives the rollback above and other tests would count it.
        // Delete it after the rollback and commit that, so it is gone.
        if ($this->created_blog > 0) {
            wp_delete_site($this->created_blog);
            $this->created_blog = 0;
            self::commit_transaction();
        }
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

    /** A client from dynamic registration, approved by $user, with its first token pair. */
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

    /** A metadata document client with a live token pair for $user. */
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
        $_SERVER['REQUEST_URI']        = (string) wp_parse_url(Mcp_Resource::canonical(), PHP_URL_PATH);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $access_token;

        return (int) Bearer_Auth::resolve(0);
    }

    /**
     * Run $admin_action at the moment the token endpoint has authenticated
     * the client and redeemed its refresh token but not yet minted the new
     * pair: the allowed oauth/token audit row is written right before mint.
     * That is the race the issue describes, made deterministic.
     */
    private function during_refresh(callable $admin_action): void
    {
        $fired = false;
        add_filter(
            'pre_update_option_' . Governance_Audit_Log::OPTION,
            static function ($value) use ($admin_action, &$fired) {
                $last = is_array($value) ? end($value) : null;
                if (! $fired && is_array($last) && 'oauth/token' === ($last['ability'] ?? '') && true === ($last['allowed'] ?? null)) {
                    $fired = true;
                    $admin_action();
                }
                return $value;
            }
        );
    }

    private function refresh_cimd(string $refresh_token): array|\WP_Error
    {
        return Token_Grant::exchange([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh_token,
            'client_id'     => self::CIMD_ID,
        ]);
    }

    public function test_a_refresh_racing_block_leaves_the_client_with_no_usable_token(): void
    {
        $user    = $this->admin();
        $session = $this->connect_cimd($user);

        $this->during_refresh(static fn () => Client_Metadata_Document::deny(self::CIMD_ID));
        $raced = $this->refresh_cimd($session['refresh_token']);

        // The race is real: the pair was minted after Block removed the old one.
        $this->assertIsArray($raced, is_wp_error($raced) ? $raced->get_error_message() : '');
        $this->assertSame('denied', Client_Metadata_Document::status(self::CIMD_ID));

        $this->assertNull(Token_Store::validate($raced['access_token']));
        $this->assertSame(0, $this->authenticates_as($raced['access_token']));

        $again = $this->refresh_cimd($raced['refresh_token']);
        $this->assertInstanceOf(\WP_Error::class, $again);
        $this->assertSame('invalid_grant', $again->get_error_code());
        $this->assertSame(self::BLOCKED, $again->get_error_message());
    }

    public function test_a_refresh_racing_forget_leaves_the_client_with_no_usable_token(): void
    {
        $user    = $this->admin();
        $session = $this->connect_cimd($user);

        $this->during_refresh(static fn () => Client_Metadata_Document::forget(self::CIMD_ID));
        $raced = $this->refresh_cimd($session['refresh_token']);
        $this->assertIsArray($raced, is_wp_error($raced) ? $raced->get_error_message() : '');

        $this->assertNull(Token_Store::validate($raced['access_token']));
        $again = $this->refresh_cimd($raced['refresh_token']);
        $this->assertInstanceOf(\WP_Error::class, $again);
        $this->assertSame('invalid_grant', $again->get_error_code());
        $this->assertSame(self::REMOVED, $again->get_error_message());
    }

    public function test_a_refresh_racing_revoke_of_a_registered_client_leaves_no_usable_token(): void
    {
        $user    = $this->admin();
        $session = $this->connect_registered($user);
        $client  = $session['client'];

        $this->during_refresh(static fn () => Client_Store::revoke($client['client_id']));
        $raced = Token_Grant::exchange([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $session['tokens']['refresh_token'],
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]);
        $this->assertIsArray($raced, is_wp_error($raced) ? $raced->get_error_message() : '');
        $this->assertNull(Client_Store::get($client['client_id']));

        $this->assertNull(Token_Store::validate($raced['access_token']));
        $this->assertSame(0, $this->authenticates_as($raced['access_token']));

        $again = Token_Grant::exchange([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $raced['refresh_token'],
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]);
        $this->assertInstanceOf(\WP_Error::class, $again);
        $this->assertSame('invalid_grant', $again->get_error_code());
        $this->assertSame(self::REMOVED, $again->get_error_message());
    }

    public function test_tokens_issued_after_block_are_refused(): void
    {
        $user = $this->admin();
        $this->connect_cimd($user);
        Client_Metadata_Document::deny(self::CIMD_ID);

        $chain   = Refresh_Token_Store::new_chain_id();
        $access  = Token_Store::issue(self::CIMD_ID, $user, 'mcp', $chain);
        $refresh = Refresh_Token_Store::issue(self::CIMD_ID, $user, 'mcp', $chain);

        $this->assertNull(Token_Store::validate($access));
        $this->assertInstanceOf(\WP_Error::class, $this->refresh_cimd($refresh));
    }

    public function test_tokens_issued_after_revoke_are_refused(): void
    {
        $user    = $this->admin();
        $session = $this->connect_registered($user);
        $client  = $session['client'];
        Client_Store::revoke($client['client_id']);

        $chain   = Refresh_Token_Store::new_chain_id();
        $access  = Token_Store::issue($client['client_id'], $user, 'mcp', $chain);
        $refresh = Refresh_Token_Store::issue($client['client_id'], $user, 'mcp', $chain);

        $this->assertNull(Token_Store::validate($access));
        $this->assertInstanceOf(\WP_Error::class, Token_Grant::exchange([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
        ]));
    }

    public function test_a_client_waiting_for_approval_holds_no_usable_token(): void
    {
        update_option(Client_Metadata_Document::APPROVAL_OPTION, true);
        $user = $this->admin();
        $this->connect_cimd($user);
        $this->assertSame('pending', Client_Metadata_Document::status(self::CIMD_ID));

        $this->assertNull(Token_Store::validate(Token_Store::issue(self::CIMD_ID, $user, 'mcp')));

        Client_Metadata_Document::approve(self::CIMD_ID);
        $this->assertNotNull(Token_Store::validate(Token_Store::issue(self::CIMD_ID, $user, 'mcp')));
    }

    public function test_live_clients_keep_working(): void
    {
        $user       = $this->admin();
        $registered = $this->connect_registered($user);
        $cimd       = $this->connect_cimd($user);

        $this->assertSame($user, $this->authenticates_as($registered['tokens']['access_token']));
        $this->assertSame($user, $this->authenticates_as($cimd['access_token']));

        $refreshed = $this->refresh_cimd($cimd['refresh_token']);
        $this->assertIsArray($refreshed, is_wp_error($refreshed) ? $refreshed->get_error_message() : '');
        $this->assertNotNull(Token_Store::validate($refreshed['access_token']));
    }

    public function test_a_token_bound_to_no_known_client_is_refused(): void
    {
        $this->assertNull(Token_Store::validate(Token_Store::issue('client_never_registered', $this->admin(), 'mcp')));
    }

    public function test_the_orphan_sweep_does_not_reap_the_client_it_is_granting(): void
    {
        $user   = $this->admin();
        $client = Client_Store::create(['Assistant'], ['https://example.com/cb']);
        // The registration is older than the orphan grace and holds no token yet.
        $stored = get_option(Client_Store::OPTION);
        $stored[ $client['client_id'] ]['created_at'] = time() - 2 * Oauth_Gc::ORPHAN_CLIENT_GRACE;
        update_option(Client_Store::OPTION, $stored);

        wp_set_current_user($user);
        $grant = Authorization_Grant::authorize([
            'response_type'         => 'code',
            'client_id'             => $client['client_id'],
            'redirect_uri'          => 'https://example.com/cb',
            'code_challenge'        => self::CHALLENGE,
            'code_challenge_method' => 'S256',
            'scope'                 => 'mcp',
        ]);
        $this->assertIsArray($grant);
        wp_set_current_user(0);

        Oauth_Gc::reset_throttle();
        $tokens = Token_Grant::exchange([
            'grant_type'    => 'authorization_code',
            'code'          => $grant['code'],
            'redirect_uri'  => 'https://example.com/cb',
            'client_id'     => $client['client_id'],
            'client_secret' => $client['client_secret'],
            'code_verifier' => self::VERIFIER,
        ]);
        $this->assertIsArray($tokens, is_wp_error($tokens) ? $tokens->get_error_message() : '');

        $this->assertNotNull(Client_Store::get($client['client_id']));
        $this->assertSame($user, $this->authenticates_as($tokens['access_token']));
    }

    public function test_the_registry_never_drops_a_client_that_holds_a_token(): void
    {
        $user = $this->admin();
        $this->connect_cimd($user);
        for ($i = 0; $i < Client_Metadata_Document::MAX_CLIENTS + 5; $i++) {
            Client_Metadata_Document::admit(['client_id' => 'https://client' . $i . '.example/meta.json', 'client_name' => 'C' . $i, 'redirect_uris' => ['https://client' . $i . '.example/cb']]);
        }

        $this->assertSame('seen', Client_Metadata_Document::status(self::CIMD_ID));
        $this->assertLessThanOrEqual(Client_Metadata_Document::MAX_CLIENTS + 1, count(Client_Metadata_Document::clients()));
    }

    /**
     * An MCP request carrying $access_token, run the way WP_REST_Server
     * serves it: authentication errors first, then rest_post_dispatch.
     */
    private function mcp_response(string $access_token): \WP_REST_Response
    {
        (new Bearer_Auth())->register();
        wp_set_current_user(0);
        $this->authenticates_as($access_token);
        $result = apply_filters('rest_authentication_errors', null);
        $this->assertWPError($result, 'The request is refused before it runs.');

        $response = rest_convert_error_to_response($result);

        return apply_filters('rest_post_dispatch', $response, rest_get_server(), new \WP_REST_Request('POST', Mcp_Resource::route()));
    }

    private function assert_user_sees(\WP_REST_Response $response, string $message, string $connection = self::CONNECTION, string $mcp = self::MCP_URL): void
    {
        $this->assertSame(401, $response->get_status());
        $body = $response->get_data();
        $this->assertSame('invalid_token', $body['code']);
        $this->assertSame($message, $body['message']);
        $this->assertSame($connection, $body['data']['connection_url']);
        $this->assertSame($mcp, $body['data']['mcp_url']);
        $this->assertSame(
            sprintf('Bearer error="invalid_token", error_description="%s", resource_metadata="%s"', $message, Mcp_Resource::metadata_url()),
            $response->get_headers()['WWW-Authenticate'] ?? null
        );
        $this->assertLessThan(320, strlen($message), 'The message stays short.');
    }

    public function test_what_users_see_when_their_connection_was_revoked(): void
    {
        $user    = $this->admin();
        $session = $this->connect_registered($user);
        Client_Store::revoke($session['client']['client_id']);
        // A token minted by a refresh that raced the revoke.
        $raced = Token_Store::issue($session['client']['client_id'], $user, 'mcp');

        $this->assert_user_sees($this->mcp_response($raced), self::REMOVED);
    }

    public function test_what_users_see_when_the_site_no_longer_knows_their_app(): void
    {
        $user = $this->admin();
        $this->connect_cimd($user);
        Client_Metadata_Document::forget(self::CIMD_ID);
        $raced = Token_Store::issue(self::CIMD_ID, $user, 'mcp');

        $this->assert_user_sees($this->mcp_response($raced), self::REMOVED);
        $refresh = $this->refresh_cimd('rt_gone');
        $this->assertSame('invalid_grant', $refresh->get_error_code());
        $this->assertSame(self::REMOVED, $refresh->get_error_message());
    }

    public function test_what_users_see_when_their_app_was_blocked(): void
    {
        $user    = $this->admin();
        $session = $this->connect_cimd($user);
        Client_Metadata_Document::deny(self::CIMD_ID);
        $raced = Token_Store::issue(self::CIMD_ID, $user, 'mcp');

        $this->assert_user_sees($this->mcp_response($raced), self::BLOCKED);

        // Block removed the refresh token too; the refresh still says why.
        $refresh = $this->refresh_cimd($session['refresh_token']);
        $this->assertSame('invalid_grant', $refresh->get_error_code());
        $this->assertSame(self::BLOCKED, $refresh->get_error_message());
    }

    public function test_what_users_see_while_their_app_waits_for_approval(): void
    {
        update_option(Client_Metadata_Document::APPROVAL_OPTION, true);
        $user = $this->admin();
        $this->connect_cimd($user);

        $this->assert_user_sees($this->mcp_response(Token_Store::issue(self::CIMD_ID, $user, 'mcp')), self::PENDING);
    }

    public function test_the_token_endpoint_answers_invalid_grant_with_the_message(): void
    {
        $user = $this->admin();
        $this->connect_cimd($user);
        Client_Metadata_Document::deny(self::CIMD_ID);

        $request = new \WP_REST_Request('POST', '/wpmcp/v1/oauth/token');
        $request->set_body_params(['grant_type' => 'refresh_token', 'refresh_token' => 'rt_any', 'client_id' => self::CIMD_ID]);
        $response = (new Endpoints())->token($request);

        $this->assertSame(400, $response->get_status());
        $this->assertSame([
            'error'             => 'invalid_grant',
            'error_description' => self::BLOCKED,
            'connection_url'    => self::CONNECTION,
            'mcp_url'           => self::MCP_URL,
        ], $response->get_data());
    }

    public function test_a_site_name_with_quotes_is_escaped_in_the_challenge(): void
    {
        update_option('blogname', 'Caf' . "\u{e9}" . ' "North" \\ Shop');
        $user = $this->admin();
        $this->connect_cimd($user);
        Client_Metadata_Document::deny(self::CIMD_ID);

        $response = $this->mcp_response(Token_Store::issue(self::CIMD_ID, $user, 'mcp'));

        $this->assertSame('A site administrator blocked this app on Caf' . "\u{e9}" . ' "North" \\ Shop. They can unblock it here: ' . self::CONNECTION . '.', $response->get_data()['message']);
        $this->assertSame(
            'Bearer error="invalid_token", error_description="A site administrator blocked this app on Cafe \'North\' / Shop. They can unblock it here: ' . self::CONNECTION . '.", resource_metadata="' . Mcp_Resource::metadata_url() . '"',
            $response->get_headers()['WWW-Authenticate']
        );
    }

    public function test_a_multisite_subsite_names_its_own_screens(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Needs a multisite network (the --multisite leg).');
        }
        // A plugin in the test install still hooks the old site-creation action.
        $this->setExpectedDeprecated('wpmu_new_blog');
        $blog               = self::factory()->blog->create(['domain' => 'example.org', 'path' => '/shop/']);
        $this->created_blog = (int) $blog;
        switch_to_blog($blog);
        try {
            update_option('blogname', 'Shop');
            $user = $this->admin();
            $this->connect_cimd($user);
            Client_Metadata_Document::forget(self::CIMD_ID);

            $connection = 'http://example.org/shop/wp-admin/admin.php?page=wpmcp-connection';
            $mcp        = 'http://example.org/shop/wp-json/mcp/wpmcp-server';
            $this->assert_user_sees(
                $this->mcp_response(Token_Store::issue(self::CIMD_ID, $user, 'mcp')),
                'This connection was removed on Shop (http://example.org/shop). In your AI app, remove the WPMCP server and add it again with this address: ' . $mcp . '. A site admin approves it here: ' . $connection . '.',
                $connection,
                $mcp
            );
        } finally {
            restore_current_blog();
        }
    }

    public function test_an_unknown_client_id_with_no_token_still_fails_client_authentication(): void
    {
        $refused = Token_Grant::exchange(['grant_type' => 'refresh_token', 'refresh_token' => 'rt_guess', 'client_id' => 'client_made_up', 'client_secret' => 'x']);

        $this->assertSame('invalid_client', $refused->get_error_code());
    }

    public function test_an_expired_or_unknown_token_keeps_the_plain_challenge(): void
    {
        (new Bearer_Auth())->register();
        wp_set_current_user(0);
        $this->authenticates_as('at_not_a_token');

        $this->assertNotInstanceOf(\WP_Error::class, apply_filters('rest_authentication_errors', null));
        $response = apply_filters('rest_post_dispatch', new \WP_REST_Response(['code' => 'rest_forbidden'], 401), rest_get_server(), new \WP_REST_Request('POST', Mcp_Resource::route()));
        $this->assertSame('Bearer resource_metadata="' . Mcp_Resource::metadata_url() . '"', $response->get_headers()['WWW-Authenticate'] ?? null);
    }
}
