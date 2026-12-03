<?php

namespace WPMCP\Tests\Free\Release;

use PHPUnit\Framework\TestCase;

/**
 * Plugin Check runs every check in one WP-CLI process, capped by
 * WP_MAX_MEMORY_LIMIT (256M by default). A full scan of the directory build
 * peaks just above that, so the push to main 1ace1bd7 failed with "Allowed
 * memory size of 268435456 bytes exhausted" while every scoped pull request
 * scan passed. CI raises the cap through one override file, and the local
 * runner (bin/plugin-check-local.sh, run by bin/ci-local.sh) reads the same
 * file, so the two cannot drift apart. The same file takes WordPress from the
 * wordpress.org zip, not the GitHub clone that answered 403 on a rerun. These
 * tests keep that wiring in place.
 */
class PluginCheckMemoryCapTest extends TestCase
{
    private const OVERRIDE = '.github/ci/plugin-check.wp-env.override.json';

    /** The measured full-scan peak was about 257M; keep twice the old cap. */
    private const MIN_CAP_MB = 512;

    private static function read(string $path): string
    {
        $file = dirname(__DIR__, 3) . '/' . $path;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_the_override_raises_the_cap_with_room_to_spare(): void
    {
        $override = json_decode(self::read(self::OVERRIDE), true);
        $this->assertIsArray($override, self::OVERRIDE . ' is not valid JSON');
        $cap = (string) ($override['config']['WP_MAX_MEMORY_LIMIT'] ?? '');
        $this->assertSame(1, preg_match('/^(\d+)M$/', $cap, $m), 'WP_MAX_MEMORY_LIMIT must be set in megabytes, as "512M"');
        $this->assertGreaterThanOrEqual(self::MIN_CAP_MB, (int) $m[1]);
    }

    /** wp-env's default ("core": null) clones github.com/WordPress/WordPress, which answered 403 in CI. */
    public function test_the_override_takes_wordpress_from_wordpress_org(): void
    {
        $override = json_decode(self::read(self::OVERRIDE), true);
        $this->assertSame('https://wordpress.org/latest.zip', $override['core'] ?? null);
    }

    public function test_ci_installs_the_override_before_the_plugin_check_action(): void
    {
        $ci = self::read('.github/workflows/ci.yml');
        $this->assertSame(1, preg_match('/^  plugin-check:\n(.*?)(?=^  [a-z][\w-]*:\n|\z)/ms', $ci, $job), 'ci.yml has no plugin-check job');

        $copy = strpos($job[1], 'cp ' . self::OVERRIDE . ' .wp-env.override.json');
        $action = strpos($job[1], 'uses: wordpress/plugin-check-action@');
        $this->assertNotFalse($copy, 'the plugin-check job must copy ' . self::OVERRIDE . ' to .wp-env.override.json');
        $this->assertNotFalse($action, 'the plugin-check job no longer uses the Plugin Check action');
        $this->assertLessThan($action, $copy, 'the override must be in place before the action starts wp-env');
    }

    public function test_the_local_runner_uses_the_same_override(): void
    {
        $runner = self::read('bin/plugin-check-local.sh');
        $this->assertStringContainsString(self::OVERRIDE, $runner);
        $this->assertStringContainsString('wp plugin check wpmcp', $runner);

        $ci_local = self::read('bin/ci-local.sh');
        $this->assertStringContainsString('bin/plugin-check-local.sh', $ci_local);
    }
}
