<?php

namespace WPMCP\Tests\Free\MCP;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Registrar;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\Dispatch\Call_Tool;
use WPMCP\Tools\Redirects\Redirect_Store;

/**
 * Issue #1271: a core write tool refuses an argument its input schema does
 * not declare, before anything is written. A caller that passes dry_run to
 * a tool that has no dry run must never get a real write.
 */
class UndeclaredArgumentsTest extends \WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create([ 'role' => 'administrator' ]));
        if (is_multisite()) {
            grant_super_admin(get_current_user_id());
        }
    }

    public function test_create_redirect_with_dry_run_is_refused_and_writes_nothing(): void
    {
        $snapshots = Snapshot_Store::row_count();

        $result = wp_get_ability('wpmcp/create-redirect')->execute([
            'source'         => '/wpmcp-1271-old',
            'target_post_id' => self::factory()->post->create(),
            'status_code'    => 301,
            'dry_run'        => true,
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_args', $result->get_error_code());
        $this->assertStringContainsString('does not take dry_run', $result->get_error_message());
        $this->assertStringContainsString('It takes source, target, target_post_id', $result->get_error_message());
        $this->assertStringContainsString('Nothing was changed', $result->get_error_message());
        $data = $result->get_error_data();
        $this->assertSame([ 'dry_run' ], $data['unknown']);
        $this->assertContains('source', $data['allowed']);
        $this->assertContains('session_id', $data['allowed']);

        $this->assertNull(Redirect_Store::find_by_source('/wpmcp-1271-old'), 'No redirect was written.');
        $this->assertSame($snapshots, Snapshot_Store::row_count(), 'No operation was recorded.');
    }

    public function test_every_unknown_key_is_named(): void
    {
        $result = wp_get_ability('wpmcp/create-redirect')->execute([
            'source'  => '/wpmcp-1271-two',
            'target'  => '/elsewhere',
            'dry_run' => true,
            'force'   => 1,
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame([ 'dry_run', 'force' ], $result->get_error_data()['unknown']);
        $this->assertNull(Redirect_Store::find_by_source('/wpmcp-1271-two'));
    }

    public function test_the_same_call_without_the_unknown_key_still_writes(): void
    {
        $result = wp_get_ability('wpmcp/create-redirect')->execute([
            'source' => '/wpmcp-1271-ok',
            'target' => '/elsewhere',
        ]);

        $this->assertIsArray($result);
        $this->assertNotNull(Redirect_Store::find_by_source('/wpmcp-1271-ok'));
    }

    /** Every core write tool, not only redirects. */
    public function test_another_core_write_tool_refuses_an_undeclared_key(): void
    {
        $post_id = self::factory()->post->create([ 'post_title' => 'Before' ]);

        $result = wp_get_ability('wpmcp/update-post')->execute([
            'post_id' => $post_id,
            'title'   => 'After',
            'dry_run' => true,
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_args', $result->get_error_code());
        $this->assertSame('Before', get_post($post_id)->post_title, 'The post was not changed.');
    }

    /** call-tool forwards its arguments to the same check. */
    public function test_call_tool_forwarding_an_undeclared_key_is_refused(): void
    {
        $result = (new Call_Tool())->handle([
            'name'      => 'wpmcp/create-redirect',
            'arguments' => [ 'source' => '/wpmcp-1271-call', 'target' => '/x', 'dry_run' => true ],
        ]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('invalid_args', $result->get_error_code());
        $this->assertNull(Redirect_Store::find_by_source('/wpmcp-1271-call'));
    }

    /** Reads keep answering: the issue asks write tools to refuse. */
    public function test_a_read_tool_still_answers_with_an_extra_key(): void
    {
        $result = wp_get_ability('wpmcp/list-redirects')->execute([ 'limit' => 2, 'bogus_arg' => 1 ]);

        $this->assertNotInstanceOf(\WP_Error::class, $result);
    }

    /**
     * A schema that states additionalProperties or patternProperties, or
     * lists no properties, decides for itself and is left alone, as the
     * dispatcher check does (issue #956). Keys listed in a top-level oneOf,
     * anyOf or allOf branch count as declared.
     */
    public function test_the_check_follows_the_schema(): void
    {
        $tool = static fn (array $schema, string $operation = 'update'): Ability => new Ability(
            'wpmcp/test-1271',
            'free',
            'Test tool.',
            $schema,
            static fn (array $args): array => $args,
            'edit_posts',
            'content',
            $operation
        );
        $props = [ 'a' => [ 'type' => 'string' ] ];
        $extra = [ 'a' => 'x', 'b' => 'y' ];

        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props, 'additionalProperties' => true ]), $extra));
        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props, 'patternProperties' => [ '^b' => [] ] ]), $extra));
        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object' ]), $extra));
        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props ], 'read'), $extra), 'A read-only tool is not checked.');
        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props, 'oneOf' => [ [ 'properties' => [ 'b' => [] ] ] ] ]), $extra));
        $this->assertNull(Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props ]), [ 'a' => 'x' ]));

        $refusal = Registrar::undeclared_args_refusal($tool([ 'type' => 'object', 'properties' => $props ]), $extra);
        $this->assertInstanceOf(\WP_Error::class, $refusal);
        $this->assertSame('invalid_args', $refusal->get_error_code());
        $this->assertSame('Tool "wpmcp-test-1271" does not take b. It takes a. Nothing was changed.', $refusal->get_error_message());
        $this->assertSame([ 'b' ], $refusal->get_error_data()['unknown']);
        $this->assertSame([ 'a' ], $refusal->get_error_data()['allowed']);

        // Issue #1292: the refusal carries the issue #627 contract.
        $contract = $refusal->get_error_data()['unavailable'];
        $this->assertSame('input_invalid', $contract['reason']);
        $this->assertSame('Leave out b and call again; it takes a.', $contract['action']['text']);
        $this->assertSame('with_different_input', $contract['retryable']);
        $this->assertSame(\WPMCP\MCP\Unavailable::docs_url('input_invalid'), $contract['docs_url']);
    }
}
