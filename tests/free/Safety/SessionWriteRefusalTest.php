<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Safety;

use WPMCP\Governance\Governance;
use WPMCP\Identity\Identity_Context;
use WPMCP\Identity\Identity_Store;
use WPMCP\Integrations\Integration_Dispatcher;
use WPMCP\MCP\Refusal_Result;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\MCP\Unavailable;
use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tests\Free\MCP\Mcp_Wire;
use WPMCP\Tools\Migration\Find_Replace_Content;

/**
 * A write into a session another user started is refused with its own
 * reason code (issue #1267), not the generic ability_callback_exception:
 * session_not_owned, isError, and the issue #627 envelope with the action
 * to take, from a core write over the wire and from an integration write.
 * A session written with no user gets the same code with its own message.
 * Nothing is written in either case.
 */
final class SessionWriteRefusalTest extends \WP_UnitTestCase
{
    use Mcp_Wire;

    private int $admin;

    private int $editor;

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
        Rate_Limiter::set_clock_override(static fn (): int => 1_790_001_267);
        add_filter('wpmcp_rate_limit', static fn (): int => 100000);
        $this->admin  = self::factory()->user->create([ 'role' => 'administrator' ]);
        $this->editor = self::factory()->user->create([ 'role' => 'editor' ]);
    }

    protected function tearDown(): void
    {
        $this->restore_wire();
        remove_all_filters('wpmcp_rate_limit');
        Rate_Limiter::set_clock_override(null);
        Identity_Context::set_current_for_tests(null);
        Governance::reset_for_tests();
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        wp_set_current_user(0);
        parent::tearDown();
    }

    /** A named session with one undo point, written by $user_id (0: no user). */
    private function session_of(int $user_id): string
    {
        $session = wp_generate_uuid4();
        $post    = self::factory()->post->create([ 'post_status' => 'draft', 'post_title' => 'original' ]);
        wp_set_current_user($user_id);
        Safe_Mutation::run(
            [ 'object_type' => 'post', 'object_id' => $post, 'session_id' => $session, 'tool_name' => 'update-post', 'args' => [] ],
            static fn () => wp_update_post([ 'ID' => $post, 'post_title' => 'session write 1' ], true)
        );

        return $session;
    }

    private function draft_count(): int
    {
        wp_cache_delete(_count_posts_cache_key('post'), 'counts');

        return (int) wp_count_posts('post')->draft;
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

    /** @param array<string, mixed> $contract */
    private function assert_contract(array $contract): void
    {
        $this->assertSame('object_denied', $contract['reason']);
        $this->assertSame('user', $contract['action']['who']);
        $this->assertStringContainsString('session_id', $contract['action']['text']);
        $this->assertSame('with_different_input', $contract['retryable']);
        $this->assertSame(Unavailable::docs_url('object_denied'), $contract['docs_url']);
    }

    public function test_create_post_into_another_users_session_has_its_own_code_on_the_wire(): void
    {
        $session = $this->session_of($this->admin);
        wp_set_current_user($this->editor);
        $before = $this->draft_count();

        $result   = $this->stdio('wpmcp-create-post', [ 'title' => 'Should be refused', 'content' => 'x', 'status' => 'draft', 'session_id' => $session ])['result'] ?? [];
        $envelope = $this->envelope($result);

        $this->assertSame(Snapshot_Store::SESSION_NOT_OWNED, $envelope['code']);
        $this->assertSame('session_not_owned', $envelope['code']);
        $this->assertStringContainsString('started by another user', $envelope['message']);
        $this->assertSame($session, $envelope['data']['session_id']);
        $this->assert_contract($envelope);
        $this->assertSame($before, $this->draft_count(), 'Nothing was created.');
        $this->assertCount(1, Snapshot_Store::list_by_session($session), 'No row joined the session.');
    }

    public function test_a_session_with_no_recorded_owner_gets_the_same_code_with_its_own_message(): void
    {
        $session = $this->session_of(0);
        wp_set_current_user($this->editor);
        $before = $this->draft_count();

        $result = wp_get_ability('wpmcp/create-post')->execute([ 'title' => 'Should be refused', 'status' => 'draft', 'session_id' => $session ]);

        $this->assertWPError($result);
        $this->assertSame('session_not_owned', $result->get_error_code());
        $this->assertStringContainsString('no recorded owner', $result->get_error_message());
        $data = $result->get_error_data();
        $this->assertIsArray($data);
        $this->assert_contract($data['unavailable']);
        $this->assertSame($before, $this->draft_count(), 'Nothing was created.');
    }

    public function test_find_replace_content_into_another_users_session_carries_the_refusal(): void
    {
        $session = $this->session_of($this->admin);
        $post    = self::factory()->post->create([ 'post_author' => $this->editor, 'post_status' => 'draft', 'post_content' => 'find the needle-1267 here' ]);
        wp_set_current_user($this->editor);

        try {
            (new Find_Replace_Content())->handle([ 'search' => 'needle-1267', 'replace' => 'pin', 'dry_run' => false, 'confirm' => true, 'post_ids' => [ $post ], 'session_id' => $session ]);
            $this->fail('find-replace-content into another user\'s session was not refused.');
        } catch (Post_Write_Refused $e) {
            $this->assertSame('session_not_owned', $e->error()->get_error_code());
            $this->assert_contract($e->error()->get_error_data()['unavailable']);
        }
        $this->assertStringContainsString('needle-1267', get_post_field('post_content', $post), 'Nothing was replaced.');
    }

    public function test_an_integration_write_into_another_users_session_carries_the_envelope(): void
    {
        $session = $this->session_of($this->admin);
        wp_set_current_user($this->editor);
        $post = self::factory()->post->create([ 'post_author' => $this->editor, 'post_status' => 'draft', 'post_title' => 'original' ]);

        $out = ( new Session_Refusal_Fixture_Pack() )->handle_write([ 'operation' => 'retitle', 'args' => [ 'id' => $post ], 'session_id' => $session ]);

        $this->assertSame('session_not_owned', $out['error']['code'] ?? null, (string) wp_json_encode($out));
        $this->assertSame('retitle', $out['error']['data']['operation']);
        $this->assertSame($session, $out['error']['data']['session_id']);
        $this->assert_contract($out['error']['data']['unavailable']);
        $this->assertSame('original', get_post_field('post_title', $post), 'Nothing was written.');
        $this->assertCount(1, Snapshot_Store::list_by_session($session));
    }

    public function test_the_owner_and_an_administrator_still_write_into_the_session(): void
    {
        $session = $this->session_of($this->editor);
        wp_set_current_user($this->editor);
        $this->assertNull(Snapshot_Store::session_write_refusal($session));

        wp_set_current_user($this->admin);
        if (is_multisite()) {
            grant_super_admin($this->admin);
        }
        $this->assertNull(Snapshot_Store::session_write_refusal($session));
        $out = wp_get_ability('wpmcp/create-post')->execute([ 'title' => 'Joined', 'status' => 'draft', 'session_id' => $session ]);
        $this->assertIsArray($out, (string) wp_json_encode($out));
        $this->assertCount(2, Snapshot_Store::list_by_session($session));
    }
}

/** A pack with one snapshotted write op on a post. */
class Session_Refusal_Fixture_Pack extends Integration_Dispatcher
{
    public function integration(): string
    {
        return 'session-refusal-fixture';
    }

    public function is_available(): bool
    {
        return true;
    }

    protected function summary(): string
    {
        return 'Session refusal fixture';
    }

    protected function operations(): array
    {
        return [
            'retitle' => [
                'mode'         => 'write',
                'description'  => 'Retitle a post',
                'capability'   => 'edit_posts',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ] ] ],
                'snapshot'     => static fn (array $args): array => [ 'object_type' => 'post', 'object_id' => (int) $args['id'] ],
                'handler'      => static fn (array $args): array => [ 'updated' => wp_update_post([ 'ID' => (int) $args['id'], 'post_title' => 'fixture' ]) ],
            ],
        ];
    }
}
