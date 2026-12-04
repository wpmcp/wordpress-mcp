<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\Platform;

use WPMCP\Freemius\Bootstrap;
use WPMCP\Tools\Packages\List_Plugins;

/**
 * Issue #1358: with the free zip and the premium zip both installed, the
 * Plugins screen and list-plugins showed two entries under one name, because
 * scripts/build-release.sh --premium staged the free wpmcp.php header as it
 * is. The premium stage now renames the plugin through
 * scripts/lib/premium-name.sh.
 *
 * These tests install the two builds the way a site has them: the real
 * wpmcp.php and readme.txt of this checkout, once as the free copy and once
 * staged the way the premium build stages them (the shell function the build
 * calls, plus the .wpmcp-pro marker), each in its own folder under
 * WP_PLUGIN_DIR. Then they read the result through get_plugins(), which the
 * Plugins screen lists, and through the list-plugins tool.
 */
final class PremiumPluginNameTest extends \WP_UnitTestCase
{
    /** The name the free plugin ships under, which must not change. */
    private const FREE_NAME = 'WPMCP - MCP Server with Snapshot Undo for AI Agents';

    private string $free_dir = '';

    private string $pro_dir = '';

    /** @var array{0: int, 1: string} the staging call's exit status and output */
    private array $staged = [0, ''];

    public function set_up(): void
    {
        parent::set_up();
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        $suffix = bin2hex(random_bytes(4));
        $this->free_dir = 'wpmcp-name-free-' . $suffix;
        $this->pro_dir = 'wpmcp-name-pro-' . $suffix;

        foreach ([$this->free_dir, $this->pro_dir] as $dir) {
            $this->assertTrue(mkdir(WP_PLUGIN_DIR . '/' . $dir, 0777, true));
            copy($this->root() . '/wpmcp.php', WP_PLUGIN_DIR . '/' . $dir . '/wpmcp.php');
            copy($this->root() . '/readme.txt', WP_PLUGIN_DIR . '/' . $dir . '/readme.txt');
        }

        // The premium stage, as scripts/build-release.sh --premium builds it.
        file_put_contents(WP_PLUGIN_DIR . '/' . $this->pro_dir . '/.wpmcp-pro', "WP MCP premium build\n");
        $this->staged = $this->run_lib(
            'add_premium_plugin_name',
            WP_PLUGIN_DIR . '/' . $this->pro_dir . '/wpmcp.php',
            WP_PLUGIN_DIR . '/' . $this->pro_dir . '/readme.txt'
        );

        wp_clean_plugins_cache(false);
    }

    public function tear_down(): void
    {
        foreach ([$this->free_dir, $this->pro_dir] as $dir) {
            if ('' !== $dir && is_dir(WP_PLUGIN_DIR . '/' . $dir)) {
                shell_exec('rm -rf ' . escapeshellarg(WP_PLUGIN_DIR . '/' . $dir));
            }
        }
        update_option('active_plugins', []);
        wp_clean_plugins_cache(false);
        parent::tear_down();
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array{0: int, 1: string} exit status and output of one call */
    private function run_lib(string $call, string ...$files): array
    {
        $script = sprintf(
            '. %s && %s %s',
            escapeshellarg($this->root() . '/scripts/lib/premium-name.sh'),
            $call,
            implode(' ', array_map('escapeshellarg', $files))
        );
        $out = [];
        $status = 0;
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $out, $status);

        return [$status, implode("\n", $out)];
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

    /** Acceptance: the Pro entry on the Plugins page says "Pro" in its name. */
    public function test_the_pro_entry_on_the_plugins_screen_says_pro(): void
    {
        $names = $this->plugins_screen_names();

        $this->assertArrayHasKey($this->pro_file(), $names);
        $this->assertSame(
            'WPMCP Pro - MCP Server with Snapshot Undo for AI Agents',
            $names[ $this->pro_file() ],
            'the premium build is listed under the free name: ' . $this->staged[1]
        );
        $this->assertSame(0, $this->staged[0], $this->staged[1]);
    }

    /** Acceptance: the free entry keeps its current name. */
    public function test_the_free_entry_keeps_its_name(): void
    {
        $names = $this->plugins_screen_names();

        $this->assertSame(self::FREE_NAME, $names[ $this->free_file() ]);
        $this->assertSame(
            self::FREE_NAME,
            get_file_data($this->root() . '/wpmcp.php', ['name' => 'Plugin Name'])['name'],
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
        $this->assertStringStartsWith('WPMCP Pro - ', (string) ($rows[ $this->pro_file() ] ?? ''));
        $this->assertNotSame($rows[ $this->free_file() ], $rows[ $this->pro_file() ]);
    }

    /**
     * The rename touches the Plugin Name line only. Version, Update URI,
     * Text Domain and the WPMCP Flavor header are what the update path, the
     * translations and the build guard read; they stay identical.
     */
    public function test_only_the_name_differs_between_the_two_headers(): void
    {
        $headers = [
            'Version' => 'Version',
            'UpdateURI' => 'Update URI',
            'TextDomain' => 'Text Domain',
            'Flavor' => 'WPMCP Flavor',
            'RequiresWP' => 'Requires at least',
            'RequiresPHP' => 'Requires PHP',
            'Description' => 'Description',
            'Author' => 'Author',
        ];
        $free = get_file_data(WP_PLUGIN_DIR . '/' . $this->free_file(), $headers);
        $pro = get_file_data(WP_PLUGIN_DIR . '/' . $this->pro_file(), $headers);

        $this->assertSame($free, $pro);
        $this->assertSame('full', $pro['Flavor']);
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
        $this->assertTrue(wpmcp_flavor_should_defer($free, 'full', false), 'free must stand down for the renamed Pro copy');
        $this->assertFalse(wpmcp_flavor_should_defer($pro, 'full', false));
        $this->assertSame([$this->free_file()], wpmcp_pro_deactivate_free_copies($pro));
        $this->assertSame([$this->pro_file()], array_values((array) get_option('active_plugins')));

        // And back: with Pro off, the free copy boots again.
        update_option('active_plugins', [$this->free_file()]);
        $this->assertFalse(wpmcp_flavor_should_defer($free, 'full', false));
    }

    /**
     * Acceptance: updates and the licence still work. The licensing SDK
     * identifies the product by id and slug, which the build does not touch,
     * and the premium copy keeps the Update URI host and version the update
     * check reads (see test_only_the_name_differs_between_the_two_headers).
     */
    public function test_the_licensing_identity_does_not_depend_on_the_name(): void
    {
        $config = Bootstrap::config();

        $this->assertSame(WPMCP_FS_ID, $config['id']);
        $this->assertSame('wpmcp', $config['slug']);
        $this->assertSame('wpmcp-premium', $config['premium_slug']);
        $this->assertArrayNotHasKey('title', $config, 'the SDK reads the name from the header; config must not pin it');
    }

    /** Running the step twice, as a rebuilt stage would, adds "Pro" once. */
    public function test_renaming_twice_changes_nothing(): void
    {
        $main = WP_PLUGIN_DIR . '/' . $this->pro_file();
        $readme = WP_PLUGIN_DIR . '/' . $this->pro_dir . '/readme.txt';
        $once = [(string) file_get_contents($main), (string) file_get_contents($readme)];

        [$status, $out] = $this->run_lib('add_premium_plugin_name', $main, $readme);

        $this->assertSame(0, $status, $out);
        $this->assertSame($once, [(string) file_get_contents($main), (string) file_get_contents($readme)]);
        $this->assertSame(1, substr_count($once[0], 'WPMCP Pro'), 'Pro appears once in the main file');
    }

    /**
     * The premium readme title follows the header, so Plugin Check's
     * mismatched_plugin_name pair holds inside the premium zip too.
     */
    public function test_the_premium_readme_title_matches_the_premium_header(): void
    {
        $readme = (string) file_get_contents(WP_PLUGIN_DIR . '/' . $this->pro_dir . '/readme.txt');

        $this->assertStringStartsWith('=== WPMCP Pro - MCP Server with Snapshot Undo for AI Agents ===' . "\n", $readme);
        $source = (string) file_get_contents($this->root() . '/readme.txt');
        $this->assertSame(
            substr($source, (int) strpos($source, "\n")),
            substr($readme, (int) strpos($readme, "\n")),
            'only the title line changes'
        );
    }

    /** The build's check passes for the premium copy and fails for the free one. */
    public function test_the_check_tells_the_premium_header_from_the_free_one(): void
    {
        [$pro] = $this->run_lib('assert_premium_plugin_name', WP_PLUGIN_DIR . '/' . $this->pro_file());
        [$free] = $this->run_lib('assert_premium_plugin_name', WP_PLUGIN_DIR . '/' . $this->free_file());

        $this->assertSame(0, $pro);
        $this->assertSame(1, $free);
    }

    /**
     * Negative: a header that does not carry the expected free name is
     * refused, not guessed at, so a later rename of the free plugin breaks
     * the premium build loudly instead of shipping an unrenamed Pro.
     */
    public function test_an_unexpected_name_is_refused_and_left_alone(): void
    {
        $main = WP_PLUGIN_DIR . '/' . $this->free_dir . '/other.php';
        $readme = WP_PLUGIN_DIR . '/' . $this->free_dir . '/other.txt';
        file_put_contents($main, "<?php\n/**\n * Plugin Name: Something Else\n */\n");
        file_put_contents($readme, "=== Something Else ===\n");

        [$status] = $this->run_lib('add_premium_plugin_name', $main, $readme);

        $this->assertSame(2, $status);
        $this->assertStringContainsString('Plugin Name: Something Else', (string) file_get_contents($main));
        $this->assertSame("=== Something Else ===\n", (string) file_get_contents($readme));
    }

    /**
     * The premium build calls the step on its stage and gates the finished
     * zip on it; the free build never renames and fails if its zip says Pro.
     */
    public function test_the_build_renames_the_premium_stage_and_gates_both_zips(): void
    {
        $source = (string) file_get_contents($this->root() . '/scripts/build-release.sh');

        $this->assertMatchesRegularExpression('#^\. "\$ROOT/scripts/lib/premium-name\.sh"$#m', $source, 'the build sources the rename step');
        $this->assertSame(1, preg_match_all('#add_premium_plugin_name "\$STAGE/wpmcp\.php" "\$STAGE/readme\.txt"#', $source), 'the premium stage is renamed exactly once');
        $this->assertMatchesRegularExpression('#if \[ "\$PREMIUM" = 1 \]; then\n(?:[^\n]*\n)*?[^\n]*add_premium_plugin_name#', $source, 'the rename sits inside a premium-only branch');
        $this->assertStringContainsString('assert_premium_plugin_name', $source, 'the finished premium zip is checked for the Pro name');
        $this->assertStringContainsString('the free zip carries the Pro name', $source, 'the free zip is checked not to carry it');
    }
}
