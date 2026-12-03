<?php

namespace WPMCP\Tests\Free\Skills;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Registrar;
use WPMCP\Plugin;
use WPMCP\Pro\Gate;
use WPMCP\Skills\Skill_Library;
use WPMCP\Tools\Skills\List_Skills;

/**
 * Integration and builder skills (issue #850): `requires_any` availability,
 * so a skill is listed only while one of its plugins or builders is active,
 * and the bundled area skills themselves.
 */
class IntegrationSkillsTest extends \WP_UnitTestCase
{
    use Skill_Fixtures;

    /** @var Registrar|null the shared registrar, while a test swaps its own in. */
    private ?Registrar $original_registrar = null;

    protected function setUp(): void
    {
        parent::setUp();
        Skill_Library::reset();
    }

    protected function tearDown(): void
    {
        if (null !== $this->original_registrar) {
            $this->registrar_property()->setValue(Plugin::instance(), $this->original_registrar);
            $this->original_registrar = null;
        }
        Gate::set_pro_for_tests(null);
        wp_set_current_user(0);
        $this->clean_up_skill_fixtures();
        parent::tearDown();
    }

    private function registrar_property(): \ReflectionProperty
    {
        return new \ReflectionProperty(Plugin::class, 'registrar');
    }

    /**
     * Swap a fresh registrar into the plugin holding one fake dispatcher pair
     * whose catalog lists $operations (name => dependency met) and whose
     * host plugin is active when $available (catalog 'available', the
     * is_available() signal the pair refuses calls with).
     *
     * @param array<string, bool> $operations
     */
    private function use_fake_pair(string $name, array $operations, bool $available = true): void
    {
        $prop = $this->registrar_property();
        if (null === $this->original_registrar) {
            $this->original_registrar = $prop->getValue(Plugin::instance());
        }

        $pair = new class ($operations, $available) {
            /** @param array<string, bool> $ops */
            public function __construct(private array $ops, private bool $available)
            {
            }

            public function catalog(): array
            {
                $ops = [];
                foreach ($this->ops as $op => $met) {
                    $ops[] = [ 'name' => $op, 'dependency_met' => $met ];
                }
                return [ 'integration' => 'fake', 'available' => $this->available, 'operations' => $ops ];
            }

            public function handle_read(array $args): array
            {
                return [];
            }
        };

        $registrar = new Registrar();
        $registrar->register(new Ability($name, 'free', 'Fake pair for the skills suite', [ 'type' => 'object' ], [ $pair, 'handle_read' ], 'read', 'skills', 'read'));
        $prop->setValue(Plugin::instance(), $registrar);
        Skill_Library::reset();
    }

    public function test_requires_any_entries_must_be_ability_or_ability_hash_operation(): void
    {
        $this->assertSame([], Skill_Library::validate([
            'name'         => 'n',
            'description'  => 'd',
            'version'      => '1.0.0',
            'requires_any' => [ 'wpmcp/plugin-data-read#tutor-list-courses', 'wpmcp/tec-read' ],
        ], 'Body'));

        $this->assertContains('invalid_requires_any', Skill_Library::validate([
            'name'         => 'n',
            'description'  => 'd',
            'version'      => '1.0.0',
            'requires_any' => [ 'tutor-list-courses' ],
        ], 'Body'));
    }

    public function test_a_skill_is_available_when_any_one_entry_is_met(): void
    {
        $dir = $this->make_source_dir();
        $this->write_skill($dir, 'one-of-them', $this->skill_doc(['requires_any' => '[wpmcp/no-such-ability, wpmcp/get-page]']));
        $this->write_skill($dir, 'none-of-them', $this->skill_doc(['requires_any' => '[wpmcp/no-such-ability, wpmcp/no-such-pair#no-such-op]']));
        $this->use_only_source($dir);

        $list = new List_Skills();
        $this->assertSame(['one-of-them'], array_column($list->handle([])['skills'], 'slug'));

        $all    = array_column($list->handle(['include_unavailable' => true])['skills'], null, 'slug');
        $hidden = $all['none-of-them'];
        $this->assertFalse($hidden['available']);
        $this->assertSame(['wpmcp/no-such-ability', 'wpmcp/no-such-pair#no-such-op'], $hidden['missing_any']);
        $this->assertArrayNotHasKey('missing_any', $all['one-of-them']);
    }

    public function test_an_operation_entry_needs_the_operations_own_plugin_active(): void
    {
        $this->use_fake_pair('wpmcp/fake-pair-read', [ 'fake-active-op' => true, 'fake-inactive-op' => false ]);

        $dir = $this->make_source_dir();
        $this->write_skill($dir, 'active-plugin', $this->skill_doc(['requires_any' => '[wpmcp/fake-pair-read#fake-active-op]']));
        $this->write_skill($dir, 'inactive-plugin', $this->skill_doc(['requires_any' => '[wpmcp/fake-pair-read#fake-inactive-op]']));
        $this->write_skill($dir, 'unknown-op', $this->skill_doc(['requires_any' => '[wpmcp/fake-pair-read#not-an-op]']));
        $this->use_only_source($dir);

        $skills = array_column(Skill_Library::all(), 'available', 'slug');
        $this->assertTrue($skills['active-plugin']);
        $this->assertFalse($skills['inactive-plugin']);
        $this->assertFalse($skills['unknown-op']);
    }

    /**
     * Issue #1274: a pair stays registered while its host plugin is inactive
     * (so list-operations can say so), and a call answers plugin_inactive or
     * integration_unavailable. A `requires_any` (or `requires`) entry naming
     * that pair is therefore not met until the host plugin is active. The
     * fake pair takes the name of a tool the suite site really registers, so
     * the Abilities registry knows it and only the host plugin varies.
     */
    public function test_a_registered_tool_whose_host_plugin_is_inactive_does_not_make_a_skill_available(): void
    {
        $this->use_fake_pair('wpmcp/tec-read', [ 'fake-op' => true ], false);

        $dir = $this->make_source_dir();
        $this->write_skill($dir, 'bare-tool', $this->skill_doc(['requires_any' => '[wpmcp/tec-read]']));
        $this->write_skill($dir, 'tool-op', $this->skill_doc(['requires_any' => '[wpmcp/tec-read#fake-op]']));
        $this->write_skill($dir, 'all-of', $this->skill_doc(['requires' => '[wpmcp/tec-read]']));
        $this->use_only_source($dir);

        $list = new List_Skills();
        $this->assertSame([], array_column($list->handle([])['skills'], 'slug'));

        $all = array_column($list->handle(['include_unavailable' => true])['skills'], null, 'slug');
        $this->assertFalse($all['bare-tool']['available']);
        $this->assertSame(['wpmcp/tec-read'], $all['bare-tool']['missing_any']);
        $this->assertFalse($all['tool-op']['available']);
        $this->assertSame(['wpmcp/tec-read#fake-op'], $all['tool-op']['missing_any']);
        $this->assertFalse($all['all-of']['available']);
        $this->assertSame(['wpmcp/tec-read'], $all['all-of']['missing_abilities']);
    }

    public function test_a_registered_tool_whose_host_plugin_is_active_makes_a_skill_available(): void
    {
        $this->use_fake_pair('wpmcp/tec-read', [ 'fake-op' => true ], true);

        $dir = $this->make_source_dir();
        $this->write_skill($dir, 'bare-tool', $this->skill_doc(['requires_any' => '[wpmcp/tec-read]']));
        $this->write_skill($dir, 'tool-op', $this->skill_doc(['requires_any' => '[wpmcp/tec-read#fake-op]']));
        $this->write_skill($dir, 'all-of', $this->skill_doc(['requires' => '[wpmcp/tec-read]']));
        $this->use_only_source($dir);

        $skills = array_column(Skill_Library::all(), 'available', 'slug');
        $this->assertTrue($skills['bare-tool']);
        $this->assertTrue($skills['tool-op']);
        $this->assertTrue($skills['all-of']);
    }

    /**
     * The two bundled skills from issue #1274, against the real pairs: the
     * test site runs none of The Events Calendar, Modern Events Calendar,
     * Paid Memberships Pro or Paid Member Subscriptions, while their tools
     * are registered. This is the site that never ran them; what a
     * deactivated plugin leaves behind is covered by the next test for
     * Events and by PaidMembershipsProIntegrationTest for Memberships.
     */
    public function test_bundled_events_and_memberships_skills_are_hidden_while_their_plugins_are_inactive(): void
    {
        $this->assertFalse(post_type_exists('tribe_events'), 'The suite site must not run The Events Calendar.');
        $this->assertFalse(post_type_exists('mec-events'), 'The suite site must not run Modern Events Calendar.');
        $this->assertFalse(defined('PMPRO_VERSION'), 'The suite site must not run Paid Memberships Pro.');
        $this->assertFalse(defined('PMS_VERSION'), 'The suite site must not run Paid Member Subscriptions.');
        foreach (['wpmcp/tec-read', 'wpmcp/mec-read', 'wpmcp/pmpro-read'] as $tool) {
            $this->assertTrue(wp_has_ability($tool), $tool . ' stays registered, so missing means inactive, not unregistered.');
        }

        $listed = array_column((new List_Skills())->handle([])['skills'], 'slug');
        $this->assertNotContains('integrations/events', $listed);
        $this->assertNotContains('integrations/memberships', $listed);

        $all = array_column((new List_Skills())->handle(['include_unavailable' => true])['skills'], null, 'slug');
        $this->assertFalse($all['integrations/events']['available']);
        $this->assertSame(['wpmcp/tec-read', 'wpmcp/mec-read'], $all['integrations/events']['missing_any']);
        $this->assertFalse($all['integrations/memberships']['available']);
        $this->assertSame(['wpmcp/pmpro-read', 'wpmcp/plugin-data-read#pms-list-plans'], $all['integrations/memberships']['missing_any']);
    }

    /**
     * Issue #1274, the sequence the Memberships half failed on, for Events:
     * the plugin was active once and its data is still there. A deactivated
     * events plugin registers no post type, so its leftover posts and
     * options must neither list the skill nor let a read run.
     */
    public function test_events_skill_is_hidden_when_only_event_data_remains_after_deactivation(): void
    {
        $this->assertFalse(post_type_exists('tribe_events'), 'The suite site must not run The Events Calendar.');
        $this->assertFalse(post_type_exists('mec-events'), 'The suite site must not run Modern Events Calendar.');
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        self::factory()->post->create(['post_type' => 'tribe_events', 'post_status' => 'publish', 'post_title' => 'Leftover concert']);
        self::factory()->post->create(['post_type' => 'mec-events', 'post_status' => 'publish', 'post_title' => 'Leftover meetup']);
        update_option('tribe_events_calendar_options', ['did_init' => true]);
        update_option('mec_options', ['settings' => []]);
        Skill_Library::reset();

        $this->assertNotContains('integrations/events', array_column((new List_Skills())->handle([])['skills'], 'slug'));

        $all = array_column((new List_Skills())->handle(['include_unavailable' => true])['skills'], null, 'slug');
        $this->assertFalse($all['integrations/events']['available']);
        $this->assertSame(['wpmcp/tec-read', 'wpmcp/mec-read'], $all['integrations/events']['missing_any']);

        foreach (['wpmcp/tec-read' => 'The Events Calendar', 'wpmcp/mec-read' => 'Modern Events Calendar'] as $tool => $plugin) {
            $out  = wp_get_ability($tool)->execute(['operation' => 'list-events', 'args' => (object) []]);
            $json = (string) wp_json_encode($out);

            $this->assertIsArray($out, $tool . ': ' . $json);
            $this->assertContains($out['error']['code'] ?? null, ['plugin_missing', 'plugin_inactive'], $tool . ': ' . $json);
            $this->assertStringContainsString($plugin, (string) $out['error']['message'], $tool);
            $this->assertSame(admin_url('plugins.php'), $out['error']['data']['plugins_url'] ?? null, $tool);
            $this->assertStringNotContainsString('Leftover', $json, $tool . ' must not read the leftover events');
        }
    }

    /** Acceptance criterion 2 of issue #1274, Events half: an active events plugin lists the skill. */
    public function test_bundled_events_skill_is_listed_while_an_events_plugin_is_active(): void
    {
        // What The Events Calendar does while it is loaded.
        register_post_type('tribe_events', ['public' => true, 'label' => 'Events']);
        Skill_Library::reset();

        try {
            $all = array_column((new List_Skills())->handle(['include_unavailable' => true])['skills'], null, 'slug');
            $this->assertContains('integrations/events', array_column((new List_Skills())->handle([])['skills'], 'slug'));
            $this->assertTrue($all['integrations/events']['available']);
        } finally {
            unregister_post_type('tribe_events');
            Skill_Library::reset();
        }
    }

    /**
     * Issue #1274: the translation skill keeps working as before. Its
     * list-languages tool registers only while a multilingual plugin is
     * active, and is not a pair, so registered still means listed.
     */
    public function test_bundled_translation_skill_is_listed_while_its_tool_is_registered(): void
    {
        if (! wp_has_ability('wpmcp/list-languages')) {
            $this->markTestSkipped('No multilingual plugin is active in this leg.');
        }

        $listed = array_column((new List_Skills())->handle([])['skills'], 'slug');
        $this->assertContains('integrations/translation', $listed);
    }

    public function test_bundled_area_skills_are_hidden_while_their_plugins_are_inactive(): void
    {
        $this->use_fake_pair('wpmcp/plugin-data-read', [ 'tutor-list-courses' => false, 'learndash-list-courses' => false ]);

        $listed = array_column((new List_Skills())->handle([])['skills'], 'slug');
        $this->assertNotContains('integrations/lms', $listed);

        $all = array_column((new List_Skills())->handle(['include_unavailable' => true])['skills'], null, 'slug');
        $this->assertArrayHasKey('integrations/lms', $all);
        $this->assertFalse($all['integrations/lms']['available']);
    }

    public function test_a_bundled_area_skill_is_listed_once_one_of_its_plugins_is_active(): void
    {
        Gate::set_pro_for_tests(true);
        $this->use_fake_pair('wpmcp/plugin-data-read', [ 'tutor-list-courses' => false, 'learndash-list-courses' => true ]);

        $listed = array_column((new List_Skills())->handle([])['skills'], 'slug');
        $this->assertContains('integrations/lms', $listed);
    }

    public function test_plugin_specific_skills_are_not_published_in_public_discovery_documents(): void
    {
        foreach (\WPMCP\MCP\Discovery_Documents::published_skills() as $record) {
            $this->assertSame([], $record['requires_any'], 'A public document must not reveal which plugins the site runs.');
        }
    }
}
