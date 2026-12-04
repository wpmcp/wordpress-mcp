<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Platform;

use WPMCP\Freemius\Bootstrap;
use WPMCP\Tools\Packages\List_Plugins;

/**
 * Issue #1358: Pro and free must show different names on the Plugins screen
 * and in list-plugins, and the free name must not change.
 *
 * Paying sites never install our premium zip as it is. It is the upload to
 * Freemius, and Freemius makes two packages from it. Every package logged so
 * far (1.2.2, the 0.0.x throwaway tags, 2.0.0 to 2.0.5; see
 * handoff/2026-12-04/final-2.0.5/logs/freemius-verify.log) follows one rule:
 *
 * - premium package (licensed sites, the SDK updater, customer downloads):
 *   the upload's Plugin Name with " " . premium_suffix added, which is
 *   " Pro" (Bootstrap config), the Update URI set to api.freemius.com;
 * - free package (a Freemius download): the upload's Plugin Name unchanged.
 *
 * So the premium upload must carry the free name exactly: then the premium
 * package says Pro once and the free package keeps the free name. A Pro
 * name in the upload gives paying sites "Pro" twice and the free package the
 * Pro name.
 *
 * These tests stage the premium copy by running the premium header steps
 * scripts/build-release.sh runs on its stage, apply the rule above, install
 * the packages under WP_PLUGIN_DIR the way a site has them, and read them
 * through get_plugins() (the Plugins screen) and the list-plugins tool.
 */
final class PremiumPluginNameTest extends \WP_UnitTestCase
{
    /** The name the free plugin ships under, which must not change. */
    public const FREE_NAME = 'WPMCP - MCP Server with Snapshot Undo for AI Agents';

    /** The licensing host Freemius writes into the premium package's Update URI. */
    private const FREEMIUS_UPDATE_URI = 'https://api.freemius.com';

    /** The free zip from GitHub, as installed. */
    private string $free_dir = '';

    /** The premium package Freemius delivers to licensed sites. */
    private string $pro_dir = '';

    /** The free package Freemius generates from the same upload. */
    private string $fs_free_dir = '';

    /** The premium upload as the build stages it, before Freemius. */
    private string $upload_dir = '';

    /** @var array{0: int, 1: string} the staging call's exit status and output */
    private array $staged = [0, ''];

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        $suffix = bin2hex(random_bytes(4));
        $this->free_dir = 'wpmcp-name-free-' . $suffix;
        $this->pro_dir = 'wpmcp-name-pro-' . $suffix;
        $this->fs_free_dir = 'wpmcp-name-fsfree-' . $suffix;
        $this->upload_dir = rtrim(sys_get_temp_dir(), '/') . '/wpmcp-name-upload-' . $suffix;

        $this->assertTrue(mkdir($this->upload_dir, 0777, true));
        copy(self::root() . '/wpmcp.php', $this->upload_dir . '/wpmcp.php');
        copy(self::root() . '/readme.txt', $this->upload_dir . '/readme.txt');
        file_put_contents($this->upload_dir . '/.wpmcp-pro', "WP MCP premium build\n");
        $this->staged = self::stage_premium_like_the_build($this->upload_dir);

        foreach ([$this->free_dir, $this->pro_dir, $this->fs_free_dir] as $dir) {
            $this->assertTrue(mkdir(WP_PLUGIN_DIR . '/' . $dir, 0777, true));
        }
        copy(self::root() . '/wpmcp.php', WP_PLUGIN_DIR . '/' . $this->free_dir . '/wpmcp.php');
        copy(self::root() . '/readme.txt', WP_PLUGIN_DIR . '/' . $this->free_dir . '/readme.txt');

        $upload_main = (string) file_get_contents($this->upload_dir . '/wpmcp.php');
        file_put_contents(WP_PLUGIN_DIR . '/' . $this->pro_dir . '/wpmcp.php', self::freemius_premium_header($upload_main));
        copy($this->upload_dir . '/readme.txt', WP_PLUGIN_DIR . '/' . $this->pro_dir . '/readme.txt');
        copy($this->upload_dir . '/.wpmcp-pro', WP_PLUGIN_DIR . '/' . $this->pro_dir . '/.wpmcp-pro');
        file_put_contents(WP_PLUGIN_DIR . '/' . $this->fs_free_dir . '/wpmcp.php', $upload_main);

        wp_clean_plugins_cache(false);
    }

    public function tear_down(): void
    {
        foreach ([$this->free_dir, $this->pro_dir, $this->fs_free_dir] as $dir) {
            if ('' !== $dir && is_dir(WP_PLUGIN_DIR . '/' . $dir)) {
                shell_exec('rm -rf ' . escapeshellarg(WP_PLUGIN_DIR . '/' . $dir));
            }
        }
        if ('' !== $this->upload_dir && is_dir($this->upload_dir)) {
            shell_exec('rm -rf ' . escapeshellarg($this->upload_dir));
        }
        update_option('active_plugins', []);
        wp_clean_plugins_cache(false);
        parent::tear_down();
    }

    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Runs on <dir>/wpmcp.php and <dir>/readme.txt every step the premium
     * branch of scripts/build-release.sh runs on $STAGE/wpmcp.php or
     * $STAGE/readme.txt, with the libraries the build sources.
     *
     * @return array{0: int, 1: string} exit status and output
     */
    public static function stage_premium_like_the_build(string $dir): array
    {
        $build = (string) file_get_contents(self::root() . '/scripts/build-release.sh');

        preg_match_all('#^\. "\$ROOT/(scripts/lib/[a-z0-9-]+\.sh)"$#m', $build, $libs);
        $block = '';
        foreach (preg_split('#^if \[ "\$PREMIUM" = 1 \]; then$#m', $build) ?: [] as $i => $part) {
            if ($i > 0 && preg_match('#^(.*?)^fi$#ms', $part, $m) && str_contains($m[1], '"$STAGE/wpmcp.php"')) {
                $block = $m[1];
                break;
            }
        }
        preg_match_all('#^\s*([a-z_]+(?: "\$STAGE/(?:wpmcp\.php|readme\.txt)")+)#m', $block, $calls);

        $script = 'set -e; ROOT=' . escapeshellarg(self::root()) . '; STAGE=' . escapeshellarg($dir) . ';';
        foreach ($libs[1] as $lib) {
            $script .= ' . "$ROOT/' . $lib . '";';
        }
        foreach ($calls[1] as $call) {
            $script .= ' ' . $call . ';';
        }

        $out = [];
        $status = 0;
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $out, $status);

        return [$status, implode("\n", $out)];
    }

    /** The Plugin Name header of a main file's text, or ''. */
    public static function plugin_name(string $main): string
    {
        return preg_match('/^[ \t]*\*[ \t]*Plugin Name:[ \t]*([^\r\n]+)/mi', $main, $m) ? trim($m[1]) : '';
    }

    /**
     * The main file of the premium package Freemius makes from an upload,
     * per the rule in the class comment: " " . premium_suffix added to the
     * Plugin Name, the Update URI set to the licensing host.
     */
    public static function freemius_premium_header(string $upload_main): string
    {
        $suffix = ' ' . trim((string) Bootstrap::config()['premium_suffix']);
        $main = (string) preg_replace('/^([ \t]*\*[ \t]*Plugin Name:[ \t]*[^\r\n]*?)[ \t]*$/mi', '${1}' . $suffix, $upload_main, 1);

        return (string) preg_replace('/^([ \t]*\*[ \t]*Update URI:[ \t]*)[^\r\n]*$/mi', '${1}' . self::FREEMIUS_UPDATE_URI, $main, 1);
    }

    private function free_file(): string
    {
        return $this->free_dir . '/wpmcp.php';
    }

    private function pro_file(): string
    {
        return $this->pro_dir . '/wpmcp.php';
    }

    /** @return array<string, string> plugin file => Name, as the Plugins screen lists them */
    private function plugins_screen_names(): array
    {
        $names = [];
        foreach (get_plugins() as $file => $data) {
            $names[ $file ] = (string) $data['Name'];
        }

        return $names;
    }

    /** Acceptance: the Pro entry on the Plugins page says "Pro" in its name, once. */
    public function test_the_pro_entry_on_the_plugins_screen_says_pro_once(): void
    {
        $this->assertSame(0, $this->staged[0], $this->staged[1]);
        $names = $this->plugins_screen_names();

        $this->assertArrayHasKey($this->pro_file(), $names);
        $this->assertSame(1, preg_match_all('/\bPro\b/', $names[ $this->pro_file() ]), 'Pro must appear exactly once: ' . $names[ $this->pro_file() ]);
        $this->assertSame(self::FREE_NAME . ' Pro', $names[ $this->pro_file() ]);
    }

    /**
     * Acceptance: the free entry keeps its current name, for the GitHub zip
     * and for the free package Freemius generates from the premium upload.
     */
    public function test_the_free_entries_keep_their_name(): void
    {
        $names = $this->plugins_screen_names();

        $this->assertSame(self::FREE_NAME, $names[ $this->free_file() ]);
        $this->assertSame(self::FREE_NAME, $names[ $this->fs_free_dir . '/wpmcp.php' ], 'the free package Freemius makes from the upload must keep the free name');
        $this->assertSame(
            self::FREE_NAME,
            get_file_data(self::root() . '/wpmcp.php', ['name' => 'Plugin Name'])['name'],
            'the source wpmcp.php, which the free zip ships, keeps the free name'
        );
    }

    /** Acceptance: list-plugins shows a different name for each. */
    public function test_list_plugins_shows_a_different_name_for_each_build(): void
    {
        $rows = [];
        foreach ((new List_Plugins())->handle([])['plugins'] as $row) {
            $rows[ $row['file'] ] = $row['name'];
        }

        $this->assertSame(self::FREE_NAME, $rows[ $this->free_file() ] ?? null);
        $this->assertSame(self::FREE_NAME . ' Pro', $rows[ $this->pro_file() ] ?? null);
        $this->assertNotSame($rows[ $this->free_file() ], $rows[ $this->pro_file() ]);
    }

    /**
     * The premium upload carries the free Plugin Name and readme title
     * exactly, since Freemius adds the suffix itself and copies the upload's
     * name into its free package.
     */
    public function test_the_premium_upload_carries_the_free_name_unchanged(): void
    {
        $this->assertSame(0, $this->staged[0], $this->staged[1]);
        $this->assertSame(self::FREE_NAME, self::plugin_name((string) file_get_contents($this->upload_dir . '/wpmcp.php')));
        $this->assertSame(
            (string) file_get_contents(self::root() . '/readme.txt'),
            (string) file_get_contents($this->upload_dir . '/readme.txt'),
            'the premium stage leaves readme.txt as it is'
        );
    }

    /**
     * The build's gate passes a premium zip that carries the free name and
     * fails one with a Pro name in it, whichever form it takes.
     */
    public function test_the_build_gate_refuses_a_pro_name_in_the_upload(): void
    {
        $dir = $this->upload_dir;
        $ok = $this->gate($dir . '/wpmcp.php');
        $this->assertSame(0, $ok[0], $ok[1]);

        foreach (['WPMCP Pro - MCP Server with Snapshot Undo for AI Agents', self::FREE_NAME . ' Pro', 'Something Else'] as $i => $name) {
            $file = $dir . '/bad-' . $i . '.php';
            file_put_contents($file, "<?php\n/**\n * Plugin Name: " . $name . "\n */\n");
            [$status, $out] = $this->gate($file);
            $this->assertSame(1, $status, 'the gate passed an upload named "' . $name . '": ' . $out);
        }
    }

    /** @return array{0: int, 1: string} */
    private function gate(string $main): array
    {
        $script = sprintf(
            '. %s && assert_premium_upload_name %s %s',
            escapeshellarg(self::root() . '/scripts/lib/premium-name.sh'),
            escapeshellarg($main),
            escapeshellarg(self::root() . '/wpmcp.php')
        );
        $out = [];
        $status = 0;
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $out, $status);

        return [$status, implode("\n", $out)];
    }

    /** The build runs the gate on the finished premium zip and renames nothing. */
    public function test_the_build_gates_the_premium_zip_name(): void
    {
        $source = (string) file_get_contents(self::root() . '/scripts/build-release.sh');

        $this->assertMatchesRegularExpression('#^\. "\$ROOT/scripts/lib/premium-name\.sh"$#m', $source, 'the build sources the name gate');
        $this->assertMatchesRegularExpression('#assert_premium_upload_name <\(printf \'%s\\\\n\' "\$ZIP_MAIN"\) "\$ROOT/wpmcp\.php"#', $source, 'the finished premium zip is checked');
        $this->assertStringNotContainsString('add_premium_plugin_name', $source, 'the build must not rename the premium upload');
    }

    /**
     * Acceptance: switching from free to Pro and back still works. The
     * builds find each other by the WPMCP Flavor header and the marker, never
     * by name.
     */
    public function test_switching_from_free_to_pro_and_back_still_works(): void
    {
        $free = WP_PLUGIN_DIR . '/' . $this->free_file();
        $pro = WP_PLUGIN_DIR . '/' . $this->pro_file();

        $this->assertSame('full', wpmcp_flavor_of($pro));
        $this->assertTrue(wpmcp_is_pro_build($pro));
        $this->assertFalse(wpmcp_is_pro_build($free));

        // Free to Pro: Pro takes the request and turns the free copy off.
        update_option('active_plugins', [$this->free_file(), $this->pro_file()]);
        $this->assertTrue(wpmcp_flavor_should_defer($free, 'full', false), 'free must stand down for the Pro copy');
        $this->assertFalse(wpmcp_flavor_should_defer($pro, 'full', false));
        $this->assertSame([$this->free_file()], wpmcp_pro_deactivate_free_copies($pro));
        $this->assertSame([$this->pro_file()], array_values((array) get_option('active_plugins')));

        // And back: with Pro off, the free copy boots again.
        update_option('active_plugins', [$this->free_file()]);
        $this->assertFalse(wpmcp_flavor_should_defer($free, 'full', false));
    }

    /**
     * Acceptance: updates and the licence still work. The licensing SDK
     * identifies the product by id and slug, and its own title strips the
     * " Pro" suffix (Freemius::set_name), so the delivered name changes
     * neither.
     */
    public function test_the_licensing_identity_does_not_depend_on_the_name(): void
    {
        $config = Bootstrap::config();

        $this->assertSame(WPMCP_FS_ID, $config['id']);
        $this->assertSame('wpmcp', $config['slug']);
        $this->assertSame('wpmcp-premium', $config['premium_slug']);
        $this->assertSame('Pro', $config['premium_suffix']);
        $this->assertArrayNotHasKey('title', $config, 'the SDK reads the name from the header; config must not pin it');
    }
}
