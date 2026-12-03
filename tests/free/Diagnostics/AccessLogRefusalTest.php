<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Diagnostics;

use WPMCP\Governance\Governance;
use WPMCP\Identity\Identity_Context;
use WPMCP\Identity\Identity_Store;
use WPMCP\MCP\Refusal_Result;
use WPMCP\MCP\Refused;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\MCP\Unavailable;
use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Tests\Free\MCP\Mcp_Wire;
use WPMCP\Tools\Diagnostics\Access_Log_Search;
use WPMCP\Tools\Diagnostics\Get_Debug_Log;

/**
 * get-debug-log source=access refuses with reason codes a client can act on
 * (issue #1269), not ability_callback_exception: access_log_not_found with
 * the paths it tried, access_log_path_not_allowed with the allowed folders,
 * each with the issue #627 envelope, and invalid_args for a bad cursor,
 * around_file, status or date, with the envelope too since issue #1292
 * (reason input_invalid).
 */
final class AccessLogRefusalTest extends \WP_UnitTestCase
{
    use Mcp_Wire;

    private string $dir;

    /** @var string[] */
    private array $paths = [];

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Governance::reset_for_tests();
        Identity_Context::set_current_for_tests(null);
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        Rate_Limiter::set_clock_override(static fn (): int => 1_790_001_269);
        add_filter('wpmcp_rate_limit', static fn (): int => 100000);
        $admin = self::factory()->user->create([ 'role' => 'administrator' ]);
        if (is_multisite()) {
            grant_super_admin($admin);
        }
        wp_set_current_user($admin);

        $this->dir = sys_get_temp_dir() . '/wpmcp-access-refusal-' . wp_generate_password(8, false);
        mkdir($this->dir);
        $this->dir   = (string) realpath($this->dir);
        $this->paths = [ $this->dir . '/access.log' ];
        add_filter(Access_Log_Search::PATHS_FILTER, fn (): array => $this->paths);
        add_filter(Access_Log_Search::ENABLE_FILTER, '__return_true');
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . '/*') as $file) {
            unlink((string) $file);
        }
        rmdir($this->dir);
        $this->restore_wire();
        remove_all_filters(Access_Log_Search::PATHS_FILTER);
        remove_all_filters(Access_Log_Search::ENABLE_FILTER);
        remove_all_filters('wpmcp_rate_limit');
        Rate_Limiter::set_clock_override(null);
        Identity_Context::set_current_for_tests(null);
        Governance::reset_for_tests();
        delete_option(Identity_Store::OPTION);
        delete_option(Tool_Exposure::OPTION);
        wp_set_current_user(0);
        parent::tearDown();
    }

    private function write_log(): void
    {
        file_put_contents($this->dir . '/access.log', '203.0.113.7 - - [10/Oct/2026:13:55:36 +0000] "GET / HTTP/1.1" 200 512 "-" "Mozilla/5.0"' . "\n");
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function refused(array $arguments): array
    {
        $result = $this->stdio('wpmcp-get-debug-log', [ 'source' => 'access' ] + $arguments)['result'] ?? [];
        $this->assertTrue($result['isError'] ?? null, (string) wp_json_encode($result));
        $envelope = $result['_meta'][ Refusal_Result::META_KEY ] ?? null;
        $this->assertIsArray($envelope, (string) wp_json_encode($result));
        $this->assertNotSame('ability_callback_exception', $envelope['code']);

        return $envelope;
    }

    /** @param array<string, mixed> $args */
    private function thrown(array $args): \WP_Error
    {
        try {
            (new Get_Debug_Log())->handle([ 'source' => 'access' ] + $args);
        } catch (Refused $e) {
            return $e->error();
        }
        $this->fail('The call was not refused: ' . wp_json_encode($args));
    }

    public function test_a_missing_log_has_its_own_code_and_lists_the_paths_tried(): void
    {
        $this->paths = [ $this->dir . '/nope.log', $this->dir . '/also-missing.log' ];

        $envelope = $this->refused([ 'lines' => 3 ]);

        $this->assertSame('access_log_not_found', $envelope['code']);
        $this->assertSame($this->paths, $envelope['data']['tried']);
        $this->assertSame('environment', $envelope['reason']);
        $this->assertSame('developer', $envelope['action']['who']);
        $this->assertStringContainsString('WPMCP_ACCESS_LOG', $envelope['action']['text']);
        $this->assertSame('after_human_action', $envelope['retryable']);
        $this->assertFalse($envelope['hidden'], 'The tool stays listed.');
        $this->assertSame(Unavailable::docs_url('environment'), $envelope['docs_url']);
        $this->assertStringContainsString('nope.log', $envelope['message']);
    }

    public function test_a_path_outside_the_log_folders_has_its_own_code_and_lists_the_allowed_folders(): void
    {
        $this->write_log();

        $envelope = $this->refused([ 'path' => '/etc/passwd' ]);

        $this->assertSame('access_log_path_not_allowed', $envelope['code']);
        $this->assertSame('/etc/passwd', $envelope['data']['path']);
        $this->assertSame([ $this->dir ], $envelope['data']['allowed_folders']);
        $this->assertSame('object_denied', $envelope['reason']);
        $this->assertSame('with_different_input', $envelope['retryable']);
        $this->assertStringContainsString('path', $envelope['action']['text']);
        $this->assertStringNotContainsString('root:', wp_json_encode($envelope), 'Nothing of the file is read.');
    }

    public function test_a_missing_file_inside_an_allowed_folder_is_not_found(): void
    {
        $this->write_log();

        $error = $this->thrown([ 'path' => $this->dir . '/gone.log' ]);

        $this->assertSame('access_log_not_found', $error->get_error_code());
        $data = (array) $error->get_error_data();
        $this->assertSame($this->dir . '/gone.log', $data['path']);
        $this->assertSame('with_different_input', $data['unavailable']['retryable']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalid_arguments(): array
    {
        return [
            'cursor'      => [ [ 'cursor' => 'not-a-cursor' ], 'cursor' ],
            'around_file' => [ [ 'filter' => [ 'around_file' => 'no/such/file-1269.php' ] ], 'filter.around_file' ],
            'status'      => [ [ 'filter' => [ 'status' => '99' ] ], 'filter.status' ],
            'since'       => [ [ 'filter' => [ 'since' => 'not a date at all' ] ], 'filter.since' ],
            'until'       => [ [ 'filter' => [ 'until' => 'not a date at all' ] ], 'filter.until' ],
        ];
    }

    /**
     * @dataProvider invalid_arguments
     * @param array<string, mixed> $args
     */
    public function test_an_invalid_argument_is_refused_as_invalid_args(array $args, string $argument): void
    {
        $this->write_log();

        $error = $this->thrown($args);
        $this->assertSame('invalid_args', $error->get_error_code());
        $this->assertSame($argument, ((array) $error->get_error_data())['argument']);

        // Issue #1292: the bad-argument refusal carries the issue #627 contract.
        $contract = ((array) $error->get_error_data())['unavailable'];
        $this->assertSame('input_invalid', $contract['reason']);
        $this->assertSame('user', $contract['action']['who']);
        $this->assertStringContainsString($argument, $contract['action']['text']);
        $this->assertSame('with_different_input', $contract['retryable']);
        $this->assertSame(Unavailable::docs_url('input_invalid'), $contract['docs_url']);
        $this->assertFalse($contract['hidden']);

        $result = wp_get_ability('wpmcp/get-debug-log')->execute([ 'source' => 'access' ] + $args);
        $this->assertWPError($result);
        $this->assertSame('invalid_args', $result->get_error_code());
        $this->assertSame('input_invalid', ((array) $result->get_error_data())['unavailable']['reason']);
    }

    public function test_a_bad_argument_reaches_the_client_with_reason_action_retryable_and_docs_url(): void
    {
        $this->write_log();

        $envelope = $this->refused([ 'filter' => [ 'status' => '99' ] ]);

        $this->assertSame('invalid_args', $envelope['code']);
        $this->assertSame('input_invalid', $envelope['reason']);
        $this->assertSame([ 'who' => 'user', 'text' => 'Change filter.status to a status code such as 404 or a class such as 4xx.' ], $envelope['action']);
        $this->assertSame('with_different_input', $envelope['retryable']);
        $this->assertSame('https://wpmcp-pro.com/docs.html#unavailable-input-invalid', $envelope['docs_url']);
        $this->assertSame('filter.status', $envelope['data']['argument']);
    }

    public function test_the_refusals_stay_runtime_exceptions_for_direct_callers(): void
    {
        $this->paths = [ $this->dir . '/nope.log' ];
        $this->expectException(\RuntimeException::class);
        (new Get_Debug_Log())->handle([ 'source' => 'access' ]);
    }
}
