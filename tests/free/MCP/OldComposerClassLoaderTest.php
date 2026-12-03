<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\MCP;

/**
 * A plugin that bundles an old Composer must not take the site down
 * (issue #1348).
 *
 * PHP keeps the first declaration of a class. A plugin built with
 * Composer 1.x ships a Composer\Autoload\ClassLoader that has no registry of
 * loaders and no getRegisteredLoaders(); when it loads before WPMCP (its
 * directory sorts before ours, as modern-events-calendar-lite does), our own
 * vendor/autoload.php builds our loader from that class. Everything still
 * autoloads, but src/adapter-guard.php, which runs on every request right
 * after the autoloader, asked the class for its registry and died: a fatal
 * on the front end, in wp-admin and on the MCP route alike.
 *
 * None of this can be shown in the suite process, which itself runs on the
 * current ClassLoader, so every case runs in a child PHP process:
 *
 *  - tests/support/probes/old-classloader-boot.php boots WordPress through
 *    wpmcp.php on tables of its own, the way FootprintTest does, and loads
 *    the front page or calls MCP;
 *  - tests/support/probes/old-classloader-guard.php applies the guard to
 *    this checkout's vendor/ with no WordPress at all, so it also runs on
 *    the multisite leg.
 *
 * tests/support/fixtures/old-composer-plugin stands in for the other plugin.
 * Fixing the fatal by skipping the guard is not enough: the guard is what
 * keeps the bundled MCP Adapter from shadowing another copy (issue #386),
 * and the cases below hold it to that on the old ClassLoader too.
 */
final class OldComposerClassLoaderTest extends \WP_UnitTestCase
{
    private static string $prefix = '';

    /** @var array<string, array<string, mixed>> */
    private static array $requests = [];

    /** @var array<int, array<string, mixed>> */
    private static array $guards = [];

    public static function tear_down_after_class(): void
    {
        if ('' !== self::$prefix) {
            self::boot('drop', false);
            self::$prefix = '';
        }
        self::$requests = [];
        self::$guards   = [];
        parent::tear_down_after_class();
    }

    public function test_the_front_page_loads_after_a_plugin_with_an_old_classloader(): void
    {
        $record = $this->request('front', true);

        $this->assertTrue($record['old_classloader'], 'The request must run on a ClassLoader without getRegisteredLoaders(), or it shows nothing');
        $this->assertStringContainsString('old-composer-plugin', (string) $record['classloader_file'], 'The other plugin declared the ClassLoader');
        $this->assertSame(WPMCP_VERSION, $record['wpmcp_version'], 'wpmcp.php ran to its end');
        $this->assertSame(1, $record['wp_loaded'], 'WordPress finished loading');
        $this->assertTrue($record['html'], 'The front page was rendered');
    }

    public function test_mcp_answers_after_a_plugin_with_an_old_classloader(): void
    {
        $record = $this->request('mcp', true);

        $this->assertTrue($record['old_classloader'], 'The request must run on a ClassLoader without getRegisteredLoaders(), or it shows nothing');
        $this->assertSame(200, $record['initialize'], 'MCP initialize');
        $this->assertNotEmpty($record['server'], 'initialize names the server');
        $this->assertSame(200, $record['tools_list'], 'MCP tools/list');
        $this->assertGreaterThan(0, $record['tools'], 'tools/list lists the tools');
    }

    public function test_the_guard_moves_our_loader_without_a_loader_registry(): void
    {
        $guard = $this->guard(true);

        $this->assertTrue($guard['old_classloader'], 'The guard must run on a ClassLoader without getRegisteredLoaders(), or this shows nothing');
        $this->assertTrue($guard['first'], 'The guard still finds this build\'s loader and moves it');
        $this->assertFalse($guard['second'], 'The guard must be idempotent.');
        $this->assertFalse($guard['own_direct'], 'The bundled loader is still registered directly, so it can shadow the canonical adapter.');
        $this->assertTrue($guard['last_is_closure'], 'The gated loader must be appended, not prepended.');
        $this->assertTrue($guard['own_before'], 'Our own classes must still resolve.');
    }

    public function test_the_guard_still_defers_the_shared_namespaces_on_an_old_classloader(): void
    {
        $guard = $this->guard(true);

        $this->assertTrue($guard['old_classloader'], 'The guard must run on a ClassLoader without getRegisteredLoaders(), or this shows nothing');
        $this->assertFalse($guard['shared_before'], 'Before plugins_loaded the shared namespaces are someone else\'s to serve.');
        $this->assertTrue($guard['shared_after'], 'Once plugins have loaded, the bundle is the fallback again.');
    }

    /**
     * The same in a real request. The canonical MCP Adapter plugin asks
     * whether another copy is loaded while plugins are still loading; our
     * bundle must not be the one that answers.
     */
    public function test_the_bundled_adapter_waits_for_plugins_loaded_in_a_request_on_an_old_classloader(): void
    {
        $record = $this->request('mcp', true);

        $this->assertTrue($record['old_classloader'], 'The request must run on a ClassLoader without getRegisteredLoaders(), or it shows nothing');
        $this->assertFalse($record['own_direct'], 'The bundled loader is still registered directly, so it can shadow the canonical adapter.');
        $this->assertFalse($record['adapter_before'], 'The bundled MCP Adapter must not answer before plugins_loaded.');
        $this->assertGreaterThan(0, $record['tools'], 'After plugins_loaded the bundled adapter serves MCP.');
    }

    public function test_the_guard_leaves_the_other_plugins_loader_alone(): void
    {
        $guard = $this->guard(true);

        $this->assertTrue($guard['old_classloader'], 'The guard must run on a ClassLoader without getRegisteredLoaders(), or this shows nothing');
        $this->assertTrue($guard['other_direct'], 'Only this build\'s loader may be moved.');
        $this->assertTrue($guard['other_class'], 'The other plugin\'s classes must still resolve.');
    }

    public function test_the_other_plugin_still_autoloads_in_a_request(): void
    {
        $record = $this->request('front', true);

        $this->assertTrue($record['old_classloader'], 'The request must run on a ClassLoader without getRegisteredLoaders(), or it shows nothing');
        $this->assertTrue($record['other_direct'], 'Only this build\'s loader may be moved.');
        $this->assertTrue($record['other_class'], 'The other plugin\'s classes must still resolve.');
    }

    /**
     * The control for the guard cases: the same probe on the current
     * ClassLoader, which is what every site without such a plugin runs. It
     * passes before and after the fix, so a red case above is the old
     * ClassLoader's doing and not the probe's.
     */
    public function test_the_guard_is_unchanged_on_the_current_classloader(): void
    {
        $guard = $this->guard(false);

        $this->assertFalse($guard['old_classloader']);
        $this->assertStringEndsWith('/vendor/composer/ClassLoader.php', (string) $guard['classloader_file']);
        $this->assertTrue($guard['first']);
        $this->assertFalse($guard['second']);
        $this->assertFalse($guard['own_direct']);
        $this->assertTrue($guard['last_is_closure']);
        $this->assertFalse($guard['shared_before']);
        $this->assertTrue($guard['own_before']);
        $this->assertTrue($guard['shared_after']);
    }

    /** The control for the request cases, for the same reason. */
    public function test_requests_are_unchanged_on_the_current_classloader(): void
    {
        $front = $this->request('front', false);

        $this->assertFalse($front['old_classloader']);
        $this->assertSame(1, $front['wp_loaded']);
        $this->assertTrue($front['html']);
        $this->assertFalse($front['own_direct']);
        $this->assertFalse($front['adapter_before']);

        $mcp = $this->request('mcp', false);

        $this->assertFalse($mcp['old_classloader']);
        $this->assertSame(200, $mcp['initialize']);
        $this->assertSame(200, $mcp['tools_list']);
        $this->assertGreaterThan(0, $mcp['tools']);
    }

    /**
     * One request in a fresh process, on this class's own tables.
     *
     * @return array<string, mixed>
     */
    private function request(string $mode, bool $old): array
    {
        if (is_multisite()) {
            $this->markTestSkipped('The probe boots a single site. The guard cases of this class need no WordPress and run on every leg.');
        }
        if (null === self::config()) {
            $this->markTestSkipped('No wp-tests-config.php to boot a fresh WordPress from.');
        }
        $key = $mode . ($old ? ':old' : ':current');
        if (! isset(self::$requests[ $key ])) {
            if ('' === self::$prefix) {
                // The site as it was before the other plugin was activated.
                self::$prefix = 'wpocl' . getmypid() . '_';
                self::boot('drop', false);
                $this->assertArrayHasKey('user_id', self::boot('install', false), 'wp_install() into the probe tables');
                self::boot('activate', false);
            }
            self::$requests[ $key ] = self::boot($mode, $old);
        }

        return self::$requests[ $key ];
    }

    /**
     * The guard applied to this checkout's vendor/ in a fresh process.
     *
     * @return array<string, mixed>
     */
    private function guard(bool $old): array
    {
        if (! isset(self::$guards[ (int) $old ])) {
            $root   = dirname(__DIR__, 3);
            $output = (string) shell_exec(sprintf(
                '%s %s %s %s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($root . '/tests/support/probes/old-classloader-guard.php'),
                escapeshellarg($root),
                $old ? '1' : '0'
            ));
            $at     = strrpos($output, '{"old_classloader"');
            $result = false === $at ? null : json_decode(substr($output, $at), true);
            if (! is_array($result)) {
                self::fail("The guard probe died before it printed its result:\n" . self::excerpt($output));
            }
            self::$guards[ (int) $old ] = $result;
        }

        return self::$guards[ (int) $old ];
    }

    /** What a dead probe printed: from its fatal error when it names one, else the end of its output. */
    private static function excerpt(string $output): string
    {
        $at = strpos($output, 'Fatal error');

        return false === $at ? substr($output, -3000) : substr($output, $at, 1500);
    }

    private static function config(): ?string
    {
        $config = getenv('WP_TESTS_CONFIG_FILE_PATH');
        if (! $config) {
            $config = rtrim((string) getenv('WP_TESTS_DIR'), '/') . '/wp-tests-config.php';
        }

        return is_readable($config) ? $config : null;
    }

    /** @return array<string, mixed> */
    private static function boot(string $mode, bool $old): array
    {
        $root   = dirname(__DIR__, 3);
        $output = (string) shell_exec(sprintf(
            '%s %s %s %s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($root . '/tests/support/probes/old-classloader-boot.php'),
            escapeshellarg((string) self::config()),
            escapeshellarg($root),
            escapeshellarg($mode),
            escapeshellarg(self::$prefix),
            $old ? '1' : '0'
        ));
        $at     = strrpos($output, 'OLD_CLASSLOADER ');
        $record = false === $at ? null : json_decode(trim((string) strtok(substr($output, $at + 16), "\n")), true);
        if (! is_array($record)) {
            self::fail(sprintf("The %s request died before it printed its record:\n%s", $mode, self::excerpt($output)));
        }

        return $record;
    }
}
