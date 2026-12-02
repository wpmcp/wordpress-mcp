<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\MCP;

use WPMCP\Governance\Governance;
use WPMCP\Identity\Identity_Context;
use WPMCP\Identity\Identity_Store;
use WPMCP\Integrations\Integration_Dispatcher;
use WPMCP\Integrations\The_Events_Calendar_Integration;
use WPMCP\MCP\Ability;
use WPMCP\MCP\Refusal_Result;
use WPMCP\MCP\Registrar;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\MCP\Unavailable;
use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Safety\Snapshot_Store;

/**
 * Issues #1277 and #1278: refusals that used to skip the issue #627
 * contract now carry it, called directly and through call-tool.
 *
 * - #1277: a dispatcher op the caller lacks the capability for keeps its
 *   operation_denied code and gains reason capability_missing, the action
 *   with the Users link, retryable and docs_url.
 * - #1278: a caller holding the tool's capability but not the object it
 *   names (another user's post for update-post, another user's event for
 *   tec-write update-event) gets reason object_denied, retryable
 *   with_different_input, instead of a bare ability_invalid_permissions.
 */
final class OperationAndObjectRefusalEnvelopeTest extends \WP_UnitTestCase
{
    use Mcp_Wire;

    private const PAIR = 'capfixture1277';

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Snapshot_Store::install();
        Governance::reset_for_tests();
        Identity_Context::set_current_for_tests(null);
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        add_filter('wpmcp_rate_limit', static fn (): int => 100000);
    }

    protected function tearDown(): void
    {
        $this->restore_wire();
        remove_all_filters('wpmcp_rate_limit');
        remove_all_filters('wpmcp_enable_tec_write');
        Rate_Limiter::set_clock_override(null);
        Governance::reset_for_tests();
        delete_option(Tool_Exposure::OPTION);
        if (post_type_exists('tribe_events')) {
            unregister_post_type('tribe_events');
        }
        parent::tearDown();
    }

    private function log_in(string $role): int
    {
        $id = self::factory()->user->create([ 'role' => $role ]);
        wp_set_current_user($id);
        $this->forget_session();

        return $id;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function envelope(array $result): array
    {
        $this->assertTrue($result['isError'] ?? null, (string) wp_json_encode($result));
        $envelope = $result['_meta'][ Refusal_Result::META_KEY ] ?? null;
        $this->assertIsArray($envelope, (string) wp_json_encode($result));

        return $envelope;
    }

    /** A pair whose floor is edit_posts and whose one read op needs manage_options. */
    private static function pair(): Integration_Dispatcher
    {
        return new class extends Integration_Dispatcher {
            public function integration(): string
            {
                return 'capfixture1277';
            }

            public function is_available(): bool
            {
                return true;
            }

            protected function operations(): array
            {
                return [
                    'strong-read' => [
                        'mode'         => 'read',
                        'capability'   => 'manage_options',
                        'description'  => 'x',
                        'input_schema' => [ 'type' => 'object' ],
                        'handler'      => static fn (array $a): array => [ 'ran' => true ],
                    ],
                    'object-read' => [
                        'mode'         => 'read',
                        'description'  => 'x',
                        'input_schema' => [ 'type' => 'object' ],
                        'validate'     => static fn (array $a): array => [ 'code' => 'operation_denied', 'message' => 'You are not allowed to read thing 5.', 'data' => [ 'reason' => 'capability', 'id' => 5 ] ],
                        'handler'      => static fn (array $a): array => [ 'ran' => true ],
                    ],
                ];
            }
        };
    }

    /** @param array<string, mixed> $envelope */
    private function assert_capability_missing(array $envelope): void
    {
        $this->assertSame('capability_missing', $envelope['reason'] ?? null, (string) wp_json_encode($envelope));
        $this->assertSame('site_admin', $envelope['action']['who']);
        $this->assertSame(admin_url('users.php'), $envelope['action']['admin_url']);
        $this->assertSame('after_human_action', $envelope['retryable']);
        $this->assertSame(Unavailable::docs_url('capability_missing'), $envelope['docs_url']);
    }

    /** @param array<string, mixed> $envelope */
    private function assert_object_denied(array $envelope): void
    {
        $this->assertSame('object_denied', $envelope['reason'] ?? null, (string) wp_json_encode($envelope));
        $this->assertSame('with_different_input', $envelope['retryable']);
        $this->assertSame(Unavailable::docs_url('object_denied'), $envelope['docs_url']);
        $this->assertStringContainsString('Try another object', $envelope['action']['text']);
    }

    public function test_a_dispatcher_op_capability_refusal_carries_the_contract_direct_and_through_call_tool(): void
    {
        $this->log_in('editor');
        $pair = self::pair();
        $this->register_on(new Registrar(), static function (Registrar $registrar) use ($pair): void {
            foreach ($pair->abilities() as $ability) {
                $registrar->register($ability);
            }
        }, [ 'wpmcp/' . self::PAIR . '-read', 'wpmcp/' . self::PAIR . '-write' ]);
        $this->mount();

        // The dispatcher's own answer.
        $out = $pair->handle_read([ 'operation' => 'strong-read' ]);
        $this->assertSame('operation_denied', $out['error']['code'] ?? null, (string) wp_json_encode($out));
        $this->assertSame('capability', $out['error']['data']['reason']);
        $this->assertSame('capability_missing', $out['error']['data']['unavailable']['reason']);

        $arguments = [ 'operation' => 'strong-read' ];
        foreach ([ false, true ] as $modern) {
            $direct = $this->envelope($this->on_both('wpmcp-' . self::PAIR . '-read', $arguments, $modern));
            $this->assertSame('operation_denied', $direct['code']);
            $this->assert_capability_missing($direct);
            $this->assertSame('manage_options', $direct['data']['capability']);
            $this->assertSame('strong-read', $direct['data']['operation']);
        }

        $dispatched = $this->envelope($this->on_both('wpmcp-call-tool', [ 'name' => 'wpmcp/' . self::PAIR . '-read', 'arguments' => $arguments ]));
        $this->assertSame('operation_denied', $dispatched['code']);
        $this->assert_capability_missing($dispatched);
    }

    public function test_an_op_refusal_naming_its_object_is_object_denied(): void
    {
        $this->log_in('editor');

        $out = self::pair()->handle_read([ 'operation' => 'object-read' ]);

        $this->assertSame('operation_denied', $out['error']['code'] ?? null, (string) wp_json_encode($out));
        $this->assertSame(5, $out['error']['data']['id']);
        $this->assertSame('object_denied', $out['error']['data']['unavailable']['reason']);
        $this->assertSame('with_different_input', $out['error']['data']['unavailable']['retryable']);
    }

    public function test_update_post_on_another_users_post_is_object_denied_direct_and_through_call_tool(): void
    {
        $admin = $this->log_in('administrator');
        $post  = (int) self::factory()->post->create([ 'post_author' => $admin, 'post_status' => 'publish', 'post_title' => 'Owned' ]);
        $this->log_in('contributor');
        $this->mount();

        $arguments = [ 'post_id' => $post, 'title' => 'Contributor edit' ];
        foreach ([ false, true ] as $modern) {
            $result = $this->on_both('wpmcp-update-post', $arguments, $modern);
            $direct = $this->envelope($result);
            $this->assertSame('object_denied', $direct['code']);
            $this->assert_object_denied($direct);
            $this->assertStringStartsWith('Unavailable (object_denied): ', $result['content'][0]['text']);
        }

        $dispatched = $this->envelope($this->on_both('wpmcp-call-tool', [ 'name' => 'wpmcp/update-post', 'arguments' => $arguments ]));
        $this->assertSame('ability_invalid_permissions', $dispatched['code'], 'call-tool keeps core\'s code, as for every refusal inside execute().');
        $this->assert_object_denied($dispatched);
        $this->assertSame('object_denied', $dispatched['data']['refusal']);

        $this->assertSame('Owned', get_post($post)->post_title);
    }

    public function test_tec_write_update_event_on_another_users_event_is_object_denied_direct_and_through_call_tool(): void
    {
        register_post_type('tribe_events', [ 'public' => true, 'label' => 'Events', 'supports' => [ 'title', 'editor' ] ]);
        add_filter('wpmcp_enable_tec_write', '__return_true');
        $admin = $this->log_in('administrator');
        $event = (int) self::factory()->post->create([ 'post_type' => 'tribe_events', 'post_author' => $admin, 'post_status' => 'publish', 'post_title' => 'Gala' ]);
        $this->log_in('contributor');

        $pair = new The_Events_Calendar_Integration();
        [ , $write ] = $pair->abilities();
        $input = [ 'operation' => 'update-event', 'args' => [ 'event_id' => $event, 'title' => 'Contributor edit' ] ];

        // The permission decision itself.
        $denial = (new Registrar())->permission($write, $input);
        $this->assertInstanceOf(\WP_Error::class, $denial);
        $this->assertSame('object_denied', $denial->get_error_code());
        $this->assertSame('object_denied', $denial->get_error_data()['unavailable']['reason']);
        $this->assertSame('wpmcp-tec-write', $denial->get_error_data()['tool']);

        // On the wire, directly and through call-tool, as the plugin registers it.
        $this->mount();

        $direct = $this->envelope($this->on_both('wpmcp-tec-write', $input));
        $this->assertSame('object_denied', $direct['code']);
        $this->assert_object_denied($direct);

        $dispatched = $this->envelope($this->on_both('wpmcp-call-tool', [ 'name' => 'wpmcp/tec-write', 'arguments' => $input ]));
        $this->assert_object_denied($dispatched);

        $this->assertSame('Gala', get_post($event)->post_title);
    }

    public function test_a_governance_denial_stays_a_bare_denial(): void
    {
        $this->log_in('administrator');
        $ability = new Ability('wpmcp/fixture-1278-governed', 'free', 'x', [ 'type' => 'object' ], static fn (): array => [], 'edit_posts', 'content', 'update');
        Governance::set_ability_toggle('wpmcp/fixture-1278-governed', false);

        $this->assertFalse((new Registrar())->permission($ability, [ 'post_id' => 1 ]));
    }
}
