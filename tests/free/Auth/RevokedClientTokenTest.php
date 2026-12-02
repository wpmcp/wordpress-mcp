<?php

namespace WPMCP\Tests\Free\Auth;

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
        $_SERVER['REQUEST_URI']        = Mcp_Resource::relative_path();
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
        $this->assertSame('invalid_client', $again->get_error_code());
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
        $this->assertSame('invalid_client', $again->get_error_code());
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
}
