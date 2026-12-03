<?php

namespace WPMCP\Tests\Free\Integrations;

use WPMCP\Integrations\Paid_Memberships_Pro_Integration;
use WPMCP\Skills\Skill_Library;
use WPMCP\Tools\Skills\List_Skills;

/**
 * Paid Memberships Pro read integration, exercised against real PMPro custom
 * tables (levels + memberships_users) created in the test DB, so the SQL and
 * the active-member count are genuinely verified.
 *
 * Paid Memberships Pro is not loaded in the test core, and its tables exist
 * for every test here. That is the state of a site where the plugin was
 * active once and is now deactivated (issue #1274): it drops its tables only
 * when it is uninstalled. A test that needs the plugin loaded says so with
 * plugin_is_loaded(), which answers the presence filter wpmcp_pmpro_active.
 * PMPRO_VERSION itself is never defined in this process, because a constant
 * would stay defined for every later test; the two fresh-request tests at
 * the end cover the constant in a process of their own.
 */
class PaidMembershipsProIntegrationTest extends \WP_UnitTestCase
{
    private Paid_Memberships_Pro_Integration $integration;

    private static function levels(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'pmpro_membership_levels';
    }

    private static function members(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'pmpro_memberships_users';
    }

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $lv = self::levels();
        $mu = self::members();
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$lv}` (
            id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255), description LONGTEXT,
            initial_payment DECIMAL(18,8) DEFAULT 0, billing_amount DECIMAL(18,8) DEFAULT 0,
            cycle_number INT DEFAULT 0, cycle_period VARCHAR(20) DEFAULT '',
            allow_signups TINYINT DEFAULT 1, PRIMARY KEY (id))");
        $wpdb->query("CREATE TABLE IF NOT EXISTS `{$mu}` (
            id INT NOT NULL AUTO_INCREMENT, user_id INT, membership_id INT,
            status VARCHAR(20) DEFAULT 'active', PRIMARY KEY (id))");
        $wpdb->query("TRUNCATE TABLE `{$lv}`");
        $wpdb->query("TRUNCATE TABLE `{$mu}`");
        $wpdb->query($wpdb->prepare("INSERT INTO `{$lv}` (name, initial_payment, billing_amount, cycle_number, cycle_period, allow_signups) VALUES (%s,%s,%s,%d,%s,%d)", 'Gold', '99.00', '99.00', 1, 'Year', 1));
        $wpdb->query($wpdb->prepare("INSERT INTO `{$lv}` (name, initial_payment, billing_amount, cycle_number, cycle_period, allow_signups) VALUES (%s,%s,%s,%d,%s,%d)", 'Free', '0.00', '0.00', 0, '', 1));
        // two active + one cancelled member on level 1
        foreach ([['active'], ['active'], ['cancelled']] as $i => $s) {
            $wpdb->query($wpdb->prepare("INSERT INTO `{$mu}` (user_id, membership_id, status) VALUES (%d,%d,%s)", $i + 1, 1, $s[0]));
        }
        $this->integration = new Paid_Memberships_Pro_Integration();
        Skill_Library::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        remove_all_filters('wpmcp_pmpro_active');
        wp_set_current_user(0);
        $wpdb->query('DROP TABLE IF EXISTS `' . self::members() . '`');
        $wpdb->query('DROP TABLE IF EXISTS `' . self::levels() . '`');
        // The skill index is memoized: one built while the tables exist must not reach a later test.
        Skill_Library::reset();
        parent::tearDown();
    }

    /** Stand in for Paid Memberships Pro being loaded in this request. */
    private function plugin_is_loaded(): void
    {
        add_filter('wpmcp_pmpro_active', '__return_true');
        Skill_Library::reset();
    }

    /**
     * What a site has after the plugin was deactivated: its tables (setUp)
     * and no plugin code. The suite never loads Paid Memberships Pro or Paid
     * Member Subscriptions, and nothing answers the presence filter.
     */
    private function assert_only_the_tables_remain(): void
    {
        $this->assertFalse(defined('PMPRO_VERSION'), 'The suite site must not run Paid Memberships Pro.');
        $this->assertFalse(defined('PMS_VERSION'), 'The suite site must not run Paid Member Subscriptions.');
        $this->assertFalse(has_filter('wpmcp_pmpro_active'), 'Nothing may stand in for the plugin in this test.');
        global $wpdb;
        $this->assertSame('2', $wpdb->get_var('SELECT COUNT(*) FROM `' . self::levels() . '`'), 'The leftover levels table holds its rows.');
    }

    /**
     * Call the registered wpmcp/pmpro-read tool, as an MCP client does.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    private function call_tool(string $operation, array $args = [])
    {
        $ability = wp_get_ability('wpmcp/pmpro-read');
        $this->assertNotNull($ability, 'wpmcp/pmpro-read is registered');
        return $ability->execute([ 'operation' => $operation, 'args' => (object) $args ]);
    }

    /** @return array<string, array<string, mixed>> slug => list-skills row */
    private function skills(bool $include_unavailable): array
    {
        $args = $include_unavailable ? [ 'include_unavailable' => true ] : [];
        return array_column((new List_Skills())->handle($args)['skills'], null, 'slug');
    }

    // ---------------------------------------------------------------
    // Issue #1274: deactivated, tables left behind
    // ---------------------------------------------------------------

    public function test_not_available_when_only_the_tables_remain_after_deactivation(): void
    {
        $this->assert_only_the_tables_remain();

        $this->assertFalse($this->integration->is_available(), 'Leftover tables do not make the plugin active.');
        $this->assertFalse($this->integration->catalog()['available']);

        $listed = $this->integration->handle_read([ 'operation' => 'list-operations' ]);
        $this->assertArrayNotHasKey('error', $listed, 'list-operations always answers');
        $this->assertFalse($listed['result']['available']);
        $names = array_column($listed['result']['operations'], 'name');
        $this->assertContains('list-levels', $names);
        $this->assertContains('get-level', $names);
    }

    public function test_level_reads_refuse_when_only_the_tables_remain_after_deactivation(): void
    {
        $this->assert_only_the_tables_remain();
        wp_set_current_user(self::factory()->user->create([ 'role' => 'administrator' ]));

        foreach ([ 'list-levels' => [], 'get-level' => [ 'level_id' => 1 ] ] as $operation => $args) {
            $out  = $this->call_tool($operation, $args);
            $json = (string) wp_json_encode($out);

            $this->assertIsArray($out, $operation . ': ' . $json);
            $this->assertSame('integration_unavailable', $out['error']['code'] ?? null, $operation . ': ' . $json);
            $this->assertStringContainsString('host plugin is not active', (string) $out['error']['message'], $operation);
            $this->assertArrayNotHasKey('result', $out, $operation);
            $this->assertStringNotContainsString('Gold', $json, $operation . ' must not read the leftover rows');
        }
    }

    public function test_memberships_skill_is_hidden_when_only_the_tables_remain_after_deactivation(): void
    {
        $this->assert_only_the_tables_remain();
        $this->assertTrue(wp_has_ability('wpmcp/pmpro-read'), 'The tool stays registered, so missing means inactive, not unregistered.');

        $this->assertArrayNotHasKey('integrations/memberships', $this->skills(false));

        $skill = $this->skills(true)['integrations/memberships'];
        $this->assertFalse($skill['available']);
        $this->assertSame([ 'wpmcp/pmpro-read', 'wpmcp/plugin-data-read#pms-list-plans' ], $skill['missing_any']);
    }

    /** The free level reads follow the presence filter the pair's other ops already read. */
    public function test_the_presence_filter_can_switch_the_pair_off_while_its_tables_exist(): void
    {
        add_filter('wpmcp_pmpro_active', '__return_false');

        $this->assertFalse($this->integration->is_available());
        $out = $this->integration->handle_read([ 'operation' => 'list-levels' ]);
        $this->assertSame('integration_unavailable', $out['error']['code'] ?? null, (string) wp_json_encode($out));
    }

    // ---------------------------------------------------------------
    // Plugin loaded
    // ---------------------------------------------------------------

    public function test_available_while_the_plugin_is_loaded_and_its_levels_table_exists(): void
    {
        $this->plugin_is_loaded();

        $this->assertTrue($this->integration->is_available());
        $this->assertTrue($this->integration->catalog()['available']);
    }

    public function test_memberships_skill_is_listed_while_the_plugin_is_active(): void
    {
        $this->plugin_is_loaded();

        $this->assertArrayHasKey('integrations/memberships', $this->skills(false));

        $skill = $this->skills(true)['integrations/memberships'];
        $this->assertTrue($skill['available']);
        $this->assertArrayNotHasKey('missing_any', $skill);
    }

    public function test_the_tool_reads_levels_while_the_plugin_is_active(): void
    {
        $this->plugin_is_loaded();
        wp_set_current_user(self::factory()->user->create([ 'role' => 'administrator' ]));

        $out = $this->call_tool('list-levels');

        $this->assertIsArray($out);
        $this->assertArrayNotHasKey('error', $out, (string) wp_json_encode($out));
        $this->assertSame(2, $out['result']['total']);
    }

    /**
     * Not an impossible state: Paid Memberships Pro creates its tables on
     * its first wp-admin or WP-CLI request, not on activation. A plugin
     * activated through an MCP call is loaded with no tables until someone
     * opens wp-admin. The level reads must not run against a missing table.
     */
    public function test_not_available_when_the_plugin_is_loaded_but_its_levels_table_is_missing(): void
    {
        $this->plugin_is_loaded();
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS `' . self::levels() . '`');

        $this->assertFalse($this->integration->is_available());
        $out = $this->integration->handle_read([ 'operation' => 'list-levels' ]);
        $this->assertSame('integration_unavailable', $out['error']['code'] ?? null, (string) wp_json_encode($out));
    }

    public function test_list_levels_with_active_member_counts(): void
    {
        $this->plugin_is_loaded();

        $out = $this->integration->handle_read([ 'operation' => 'list-levels' ]);

        $this->assertArrayNotHasKey('error', $out);
        $this->assertSame(2, $out['result']['total']);
        $gold = $out['result']['levels'][0];
        $this->assertSame('Gold', $gold['name']);
        $this->assertSame('1 Year', $gold['cycle']);
        $this->assertSame(2, $gold['active_members'], 'cancelled member is excluded');
    }

    public function test_get_level_full_config(): void
    {
        $this->plugin_is_loaded();

        $out = $this->integration->handle_read([ 'operation' => 'get-level', 'args' => [ 'level_id' => 1 ] ]);
        $this->assertSame('Gold', $out['result']['level']['name']);
        $this->assertSame(2, $out['result']['level']['active_members']);

        $missing = $this->integration->handle_read([ 'operation' => 'get-level', 'args' => [ 'level_id' => 999 ] ]);
        $this->assertNull($missing['result']['level']);
    }

    // ---------------------------------------------------------------
    // A fresh request: the real signal, PMPRO_VERSION, with no filter
    // ---------------------------------------------------------------

    /**
     * Ask a new PHP process (tests/support/probes/pmpro-availability.php)
     * whether the pair is available, with the plugin's constant defined or
     * not, before and after its levels table exists.
     *
     * @return array{loaded: bool, filtered: bool, without_table: bool|null, with_table: bool|null, error: string|null}
     */
    private function fresh_request(bool $plugin_loaded): array
    {
        if (is_multisite()) {
            $this->markTestSkipped('The probe boots the single-site test install.');
        }
        $config = getenv('WP_TESTS_CONFIG_FILE_PATH');
        if (! $config) {
            $config = rtrim((string) getenv('WP_TESTS_DIR'), '/') . '/wp-tests-config.php';
        }
        if (! is_readable($config)) {
            $this->markTestSkipped('No wp-tests-config.php to boot a fresh WordPress from.');
        }

        $root  = dirname(__DIR__, 3);
        $probe = $root . '/tests/support/probes/pmpro-availability.php';
        $cmd   = sprintf(
            '%s %s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($probe),
            escapeshellarg($config),
            escapeshellarg($root),
            $plugin_loaded ? '1' : '0'
        );

        $output = (string) shell_exec($cmd);
        $json   = substr($output, (int) strrpos($output, '{"loaded"'));
        $result = json_decode($json, true);

        $this->assertIsArray($result, 'The probe must print its result: ' . $output);
        $this->assertNull($result['error'], 'The probe failed: ' . (string) $result['error']);
        $this->assertSame($plugin_loaded, $result['loaded'], 'The probe must start with the plugin in the state asked for');
        $this->assertFalse($result['filtered'], 'The probe must run with no presence filter, so the default decides');

        return $result;
    }

    /** The tester's state as a new request sees it: no plugin code, the levels table still there. */
    public function test_a_fresh_request_without_the_plugin_is_not_available_whatever_tables_exist(): void
    {
        $result = $this->fresh_request(false);

        $this->assertFalse($result['without_table']);
        $this->assertFalse($result['with_table'], 'A leftover levels table must not make the pair available');
    }

    /** The other side: the real constant, not a filter, makes the pair available. */
    public function test_a_fresh_request_with_the_plugin_loaded_is_available_once_its_levels_table_exists(): void
    {
        $result = $this->fresh_request(true);

        $this->assertFalse($result['without_table'], 'A loaded plugin with no levels table yet cannot serve the level reads');
        $this->assertTrue($result['with_table'], 'PMPRO_VERSION defined and the levels table present is the active state');
    }
}
