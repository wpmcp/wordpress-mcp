<?php

namespace WPMCP\MCP;

use WPMCP\Auth\Client_Access;
use WPMCP\Governance\Governance;
use WPMCP\Governance\Governance_Audit_Log;
use WPMCP\Identity\Identity_Context;
use WPMCP\Memory\Memory_Guard;
use WPMCP\Pro\Gate;
use WPMCP\RateLimit\Rate_Limiter;
use WPMCP\Safety\Creation_Targets;
use WPMCP\Safety\Operation_Context;
use WPMCP\Safety\Own_Changes;
use WPMCP\Safety\Session_Id;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Also enforces per-request scoped-identity narrowing and records every
 * governance decision to the audit log (see Governance::is_within_identity_scope()
 * and Governance_Audit_Log), on top of the pre-existing capability +
 * Governance gating (issue #50).
 * @api pro
 */
class Registrar
{
    /** @var Ability[] */
    private array $abilities = [];

    /** @var Ability[] every ability handed to register(), before any gating. */
    private array $declared = [];

    /**
     * Abilities left unregistered because their host plugin is not active
     * (issue #790), with the plugin to name in the refusal. Kept apart from
     * $declared: they are not part of the surface the ability grid shows.
     *
     * @var array<string, array{ability: Ability, plugin: string, several: bool, operations: array<string, array{name: string, several: bool}>}>
     */
    private array $held_for_plugin = [];

    /**
     * Site checks for tools this site cannot run as things stand (wpmcp-pro
     * #268, #269): the Elementor 4 atomic tools, left unregistered on an
     * Elementor 3.x or atomic-off site, and the global class and variable
     * tools, registered but refusing every call there. Each check returns
     * the refusal, or null once the site can run the tool. Never declared,
     * so it adds nothing to tools/list. See unavailable_here().
     *
     * @var array<string, array{tier: string, check: \Closure}>
     */
    private array $site_checks = [];

    /**
     * The Pro tools this copy knows by name only (issue #628), read from the
     * compiled registry on first use when none was given. See pro_catalog().
     */
    private ?Pro_Catalog $pro_catalog;

    /** @var array<string, true> abilities whose execute() has begun but not yet checked permission. */
    private static array $invoked = [];

    /**
     * The refusal behind the last denied permission callback, per ability,
     * and whether that check ran inside execute(). See permission_callback().
     *
     * @var array<string, array{error: \WP_Error, in_execute: bool}>
     */
    private static array $refusals = [];

    /** The last decision recorded by a check made outside execute(). */
    private static ?string $standalone = null;

    /** Depth of quietly() probes running: above 0, decisions are not audited. */
    private static int $quiet = 0;

    /** How many tool calls are running, counting a tool one dispatches. */
    private static int $depth = 0;

    /** Incremented as each outermost tool call starts. */
    private static int $call_id = 0;

    /**
     * The outermost tool call running right now, or 0 outside one. Lets a
     * hook tell work a wpmcp tool did from work anything else did in the
     * same request (issue #432: optimizing only the uploads the tools make).
     * @api pro
     */
    public static function current_call(): int
    {
        return self::$depth > 0 ? self::$call_id : 0;
    }

    /**
     * @param Pro_Catalog|null $pro_catalog the Pro tool names this copy knows; null reads the build's list when first needed
     *
     * @api pro
     */
    public function __construct(?Pro_Catalog $pro_catalog = null)
    {
        $this->pro_catalog = $pro_catalog;
    }

    /**
     * The Pro tools this copy knows by name only: the build's list on a copy
     * without the Pro code (the free zip), none where the Pro code is
     * loaded, whose own abilities answer. Read once, when a refusal needs it.
     */
    private function pro_catalog(): Pro_Catalog
    {
        return $this->pro_catalog ??= Pro_Catalog::for_build(
            defined('WPMCP_PRO_BUILD'),
            \WPMCP\Plugin::instance()->kernel()->registry()->data_file(Pro_Catalog::DATA_FILE)
        );
    }

    /**
     * Whether this install can run abilities of a given tier.
     *
     * The single site of the tier rule. register() (registration),
     * is_permitted() (execution) and Ability_Grid_Page (the admin read and
     * write model) all ask here, so those three models cannot drift, and the
     * directory build has exactly one body to collapse instead of three
     * hand-copied predicates.
     * @api pro
     */
    public static function tier_permitted(string $tier): bool
    {
        return 'pro' !== $tier || Gate::is_pro();
    }

    /**
     * The tier an ability needs: requires['tier'] when it declares one,
     * else its own tier (wordpress-mcp#1674). Registration, execution, the
     * availability report, the ability grid and Availability::explain() all
     * ask ability_permitted(), so they cannot disagree about one ability.
     * @api pro
     */
    public static function ability_tier(Ability $a): string
    {
        $tier = $a->requires['tier'] ?? null;
        return is_string($tier) && '' !== $tier ? $tier : $a->tier;
    }

    /** tier_permitted() for one ability's tier (ability_tier()). @api pro */
    public static function ability_permitted(Ability $a): bool
    {
        return self::tier_permitted(self::ability_tier($a));
    }

    /** @api pro */
    public function register(Ability $a): void
    {
        // Record the declaration BEFORE the tier/governance gates: the
        // ability grid (issue #78) lists governance-disabled abilities so an
        // admin can see and re-enable them, and it narrows this set by tier
        // itself (issue #161) rather than being handed a pre-narrowed one.
        // Only all()/get() feed the exposed MCP surface; declared() is a
        // display catalog and grants nothing.
        // An ability whose requires names a plugin that is not loaded is
        // held, not declared (wordpress-mcp#1114): it stays off tools/list
        // and the ability grid, as a 2.0 module whose Requires is unmet does,
        // and a call to it is told which plugin to activate (#790). A declared
        // refusal code changes only what plugin_missing() answers when the
        // plugin goes away after registration, not whether the tool is listed
        // (wordpress-mcp#1903).
        if (self::ability_permitted($a)) {
            $missing = self::unloaded_requirement($a);
            if (null !== $missing) {
                $this->hold_for_plugin($a, $missing['name']);
                return;
            }
        }
        $this->declared[ $a->name ] = $a;
        if (! self::ability_permitted($a)) {
            return;
        }
        if (! Governance::is_ability_enabled($a)) {
            return;
        }
        $this->abilities[ $a->name ] = $a;
        if (function_exists('wp_register_ability') && doing_action('wp_abilities_api_init')) {
            wp_register_ability($a->name, [
                'label'               => $a->description,
                'description'         => $a->description,
                'category'            => 'wpmcp',
                'input_schema'        => $a->input_schema,
                'execute_callback'    => $this->throttled($a),
                // Registration is not exposure. WP_Ability defaults
                // show_in_rest to false, and core gates BOTH the abilities
                // list controller and the run controller on it, so without
                // this every tool here is invisible to discovery AND
                // impossible to execute over REST/MCP. Asserted at the
                // transport boundary by tests/free/Rest/AbilityRestExposureTest.php.
                'meta'                => [ 'show_in_rest' => true ],
                // The Abilities API hands the invocation input to the
                // permission callback (WP_Ability::check_permissions($input)),
                // which is what lets a project-memory rule targeting a post id
                // or post type be decided here rather than inside each tool.
                // permission() rather than is_permitted() so a read-only
                // OAuth connection is told which scope it lacks (issue #454).
                // permission_callback() returns a bool, never a WP_Error:
                // execute() flags a WP_Error there as incorrect usage and
                // swaps it for a generic error. The refusal reaches the
                // client through permission_result() (issue #875).
                'permission_callback' => fn ($input = null) => $this->permission_callback($a, is_array($input) ? $input : []),
            ]);
        }
    }

    /**
     * Permission decision for one ability invocation. On top of the
     * pre-existing capability + Governance + identity-scope gating, 'pro'
     * tier abilities re-check the live license here (issue #54): the
     * Abilities API runs this before every execution, so a license that
     * lapses after registration cannot keep a pro tool usable. The
     * decision is audited exactly as before.
     *
     * Project-memory guardrails (issue #131) are enforced here too, and
     * deliberately at this exact spot: this method is the one gate every
     * ability passes through, so a published severity=block memory entry
     * denies uniformly across the whole surface, including abilities written
     * after the rule was created. The check runs LAST and can only narrow,
     * it never turns a denial into an allow, and a memory denial records the
     * blocking entry id in the governance audit log.
     *
     * @param array<string, mixed> $input The invocation arguments, when the
     *                                    caller has them; matching for
     *                                    post_id/post_type targets needs
     *                                    them, tool targets do not.
     * @api pro
     */
    public function is_permitted(Ability $a, array $input = []): bool
    {
        $reason  = $this->denial_reason($a, $input);
        $allowed = null === $reason;

        if (self::$quiet > 0) {
            // A probe inside quietly(): the decision is the same one, but no
            // call is being made, so there is nothing to audit (issue #733).
            return $allowed;
        }

        // One call, one row (issue #412). The adapter's tools/call and
        // core's REST run route both check permission and then call
        // execute(), which checks again. The check inside execute() (marked
        // by wp_ability_invoked) is not recorded when it repeats the
        // decision the standalone check just recorded.
        $in_execute = isset(self::$invoked[ $a->name ]);
        unset(self::$invoked[ $a->name ]);
        $signature = implode("\0", [$a->name, Identity_Context::current() ?? 'none', $allowed ? '1' : '0', (string) $reason]);
        if ($in_execute && self::$standalone === $signature) {
            self::$standalone = null;
            return $allowed;
        }

        $this->record_audit($a, $allowed, (string) $reason);
        self::$standalone = $in_execute ? null : $signature;
        return $allowed;
    }

    /**
     * is_permitted() for the Abilities API permission callback: true, or
     * false, or the insufficient_scope WP_Error when the only thing standing
     * in the way is a read-only OAuth connection (issue #454), so the MCP
     * client is told which scope the call needs, or the WP_Error naming the
     * memory tools when the input names an agent memory entry (issue #517).
     * The decision and its audit row are is_permitted()'s own.
     *
     * @param array<string, mixed> $input As for is_permitted().
     * @api pro
     */
    public function permission(Ability $a, array $input = []): bool|\WP_Error
    {
        if ($this->is_permitted($a, $input)) {
            return true;
        }

        // An input naming an agent memory entry is told to use the memory
        // tools (issue #517) rather than handed a bare permission denial.
        // A refusal names the rule that stopped the call (issue #627): an
        // identity whose scope or address rule refused it, or a project
        // memory block, instead of a bare "Permission denied".
        return Client_Access::denial($a)
            ?? self::plugin_missing($a)
            ?? self::identity_refusal($a)
            ?? Content_Guard::input_refusal($a, $input)
            ?? self::capability_refusal($a, $input)
            ?? $this->input_refusal($a, $input)
            ?? false;
    }

    /**
     * The refusal when the identity this connection acts as is why the call
     * is denied (issue #627): an unknown identity, an address the identity
     * does not allow (identity_ip_not_allowed), or a tool outside its scope
     * (identity_scope). Null when no identity is active or it allows the
     * tool. Never names the address or the identity's allowed list.
     */
    private static function identity_refusal(Ability $a): ?\WP_Error
    {
        if (null === Identity_Context::current() || Governance::is_within_identity_scope($a)) {
            return null;
        }
        $unavailable = Availability::explain_identity($a);

        return null === $unavailable ? null : $unavailable->to_wp_error();
    }

    /**
     * The refusal when the input is what denied the call (issue #627),
     * asked only after every other refusal came back empty: memory_blocked
     * with the entry id when a published severity=block project memory
     * entry matched, or object_denied when the caller holds the tool's
     * capability but may not reach a post or object the input names
     * (issue #1278: another user's post for update-post, another user's
     * event for an integration op). Null for any other denial (governance,
     * tier), which stays a bare false.
     *
     * @param array<string, mixed> $input
     */
    private function input_refusal(Ability $a, array $input): ?\WP_Error
    {
        $reason = (string) $this->denial_reason($a, $input);
        if (0 === strpos($reason, 'memory-block:')) {
            $entry = (int) substr($reason, strlen('memory-block:'));

            return Availability::memory_blocked($a, $entry)->to_wp_error('', [ 'memory_entry' => $entry ]);
        }
        // General access denials belong in the audit log, not an object refusal.
        if (
            in_array($reason, ['', 'insufficient_scope', 'tier', 'governance_disabled', 'identity_scope'], true)
            || str_starts_with($reason, 'capability_missing:')
        ) {
            return null;
        }

        return Availability::object_denied($a, $reason)->to_wp_error('', [ 'tool' => str_replace('/', '-', $a->name) ]);
    }

    /**
     * The registered permission callback: permission() as a bool. A denial
     * with a refusal (scope, plugin missing, memory entry, capability) keeps
     * the refusal aside for permission_result(), which hands it back from
     * check_permissions() when the check runs on its own (the MCP adapter,
     * stdio, core's REST run route). Inside execute() the callback's false
     * stands, so core answers ability_invalid_permissions without the
     * incorrect-usage notice a WP_Error there raises; call-tool then asks
     * explain_denial() for the message.
     *
     * On a core without wp_ability_permission_result (6.9) a check outside
     * execute() gets the refusal from the callback itself, the only way
     * out there; inside execute() it is false on every version.
     *
     * @param array<string, mixed> $input As for is_permitted().
     * @api pro
     */
    public function permission_callback(Ability $a, array $input = []): bool|\WP_Error
    {
        unset(self::$refusals[ $a->name ]);

        $result = $this->permission($a, $input);
        if (! $result instanceof \WP_Error) {
            return $result;
        }
        $in_execute                 = self::inside_execute();
        self::$refusals[ $a->name ] = [ 'error' => $result, 'in_execute' => $in_execute ];
        if ($in_execute) {
            return false;
        }

        // Outside execute() core raises no notice, but on 7.1 the filter
        // hands the refusal back, so the callback itself stays a bool. 6.9
        // has no such filter, so there the callback returns it.
        return self::core_filters_permission() ? false : $result;
    }

    /**
     * Whether this permission check was made by WP_Ability::execute(). Read
     * from the call stack rather than the wp_ability_invoked mark, which a
     * call that fails validation before its check leaves set. Only a denial
     * asks, so the cost stays off the allowed path.
     */
    private static function inside_execute(): bool
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- frame names only, no arguments.
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            if ('execute' === ($frame['function'] ?? '') && is_a($frame['class'] ?? '', 'WP_Ability', true)) {
                return true;
            }
        }
        return false;
    }

    /** Whether core runs wp_ability_permission_result (WordPress 7.1). */
    private static function core_filters_permission(): bool
    {
        return class_exists('WP_Filter_Sentinel', false);
    }

    /**
     * wp_ability_permission_result: a denial of one of our abilities by a
     * check made outside execute() becomes the refusal permission_callback()
     * kept, so the caller learns what is missing. Anything else (a grant, a
     * denial another filter made, a check inside execute()) is left alone.
     *
     * @param mixed $permission The permission result so far.
     * @param mixed $name       The ability name.
     * @return mixed
     * @api pro
     */
    public static function permission_result($permission, $name = '')
    {
        $kept = self::$refusals[ (string) $name ] ?? null;
        if (false !== $permission || null === $kept || $kept['in_execute']) {
            return $permission;
        }

        return $kept['error'];
    }

    /**
     * explain_invalid_input() for a tool this plugin registered, looked up by
     * name; anything else is returned unchanged.
     *
     * @param mixed        $result What execute() returned.
     * @param array<mixed> $input  The arguments it was given.
     * @api pro
     */
    public static function explain_invalid_input(string $name, mixed $result, array $input): mixed
    {
        if (! $result instanceof \WP_Error || 'ability_invalid_input' !== $result->get_error_code()) {
            return $result;
        }

        return self::invalid_input_refusal(\WPMCP\Plugin::instance()->registrar()->get($name), $result, $input);
    }

    /**
     * Where each Elementor write tool's expected_hash comes from, for the
     * tools whose lock is not the page's data_hash (wpmcp-pro#269): name =>
     * [read tool, field of its answer]. A tool not listed takes the page's.
     */
    private const HASH_SOURCES = [
        'wpmcp/create-global-class'        => [ 'wpmcp/list-global-classes', 'state_hash' ],
        'wpmcp/update-global-class'        => [ 'wpmcp/list-global-classes', 'state_hash' ],
        'wpmcp/delete-global-class'        => [ 'wpmcp/list-global-classes', 'state_hash' ],
        'wpmcp/reorder-global-classes'     => [ 'wpmcp/list-global-classes', 'state_hash' ],
        'wpmcp/create-global-variable'     => [ 'wpmcp/list-global-variables', 'state_hash' ],
        'wpmcp/update-global-variable'     => [ 'wpmcp/list-global-variables', 'state_hash' ],
        'wpmcp/delete-global-variable'     => [ 'wpmcp/list-global-variables', 'state_hash' ],
        'wpmcp/update-global-colors'       => [ 'wpmcp/get-global-settings', 'settings_hash' ],
        'wpmcp/update-global-typography'   => [ 'wpmcp/get-global-settings', 'settings_hash' ],
        'wpmcp/update-kit-settings'        => [ 'wpmcp/get-global-settings', 'settings_hash' ],
        'wpmcp/replace-system-colors'      => [ 'wpmcp/get-global-settings', 'settings_hash' ],
        'wpmcp/replace-system-typography'  => [ 'wpmcp/get-global-settings', 'settings_hash' ],
        'wpmcp/update-page-settings'       => [ 'wpmcp/get-elementor-data', 'settings_hash' ],
    ];

    /**
     * The read tool and answer field a tool's expected_hash comes from.
     *
     * @return array{0: string, 1: string}
     * @api pro
     */
    public static function hash_source(string $name): array
    {
        return self::HASH_SOURCES[ $name ] ?? [ 'wpmcp/get-elementor-data', 'data_hash' ];
    }

    /**
     * The Elementor write tools declare expected_hash as required, so a call
     * without it never reaches the tool: WordPress's input validation answers
     * a generic ability_invalid_input first. For that one case the agent gets
     * expected_hash_required, the code the tools use, with the step to take
     * (the read tool whose hash this tool locks on, hash_source()). A tool
     * this site cannot run at all answers that reason instead, since no hash
     * would help (unavailable_here()). Any other result, any other invalid
     * input and any other domain's tool is returned unchanged.
     *
     * @param mixed        $result What execute() returned.
     * @param array<mixed> $input  The arguments it was given.
     * @api pro
     */
    public static function invalid_input_refusal(?Ability $a, mixed $result, array $input): mixed
    {
        if (null === $a || 'elementor' !== $a->domain || ! $result instanceof \WP_Error || 'ability_invalid_input' !== $result->get_error_code()) {
            return $result;
        }
        $unavailable = \WPMCP\Plugin::instance()->registrar()->unavailable_here($a->name);
        if (null !== $unavailable) {
            return $unavailable;
        }
        $required = $a->input_schema['required'] ?? [];
        $sent     = $input['expected_hash'] ?? null;
        if (! is_array($required) || ! in_array('expected_hash', $required, true) || (is_string($sent) && '' !== $sent)) {
            return $result;
        }
        [ $read, $field ] = self::hash_source($a->name);

        return new \WP_Error(
            'expected_hash_required',
            sprintf(
                /* translators: 1: tool name, 2: the read tool, 3: the field of its answer. */
                __('"expected_hash" is required by %1$s: call %2$s first and pass back its %3$s. Nothing was changed.', 'wpmcp'),
                $a->name,
                $read,
                $field
            ),
            [ 'status' => 400 ]
        );
    }

    /**
     * Note a site check for a tool (wpmcp-pro#268, #269): $check returns the
     * refusal while this site cannot run the tool, null once it can. For a
     * tool left unregistered for that reason, call-tool and a direct call
     * answer the refusal instead of "no tool named"; for a registered one it
     * wins over an input refusal. Grants nothing and declares nothing.
     * @api pro
     */
    public function check_site(string $name, string $tier, \Closure $check): void
    {
        $this->site_checks[ $name ] = [ 'tier' => $tier, 'check' => $check ];
    }

    /**
     * The refusal of the site check noted for $name, or null when there is
     * none, the site can run it, or this install's tier could not run it
     * anyway (the tier refusal is the one to give then).
     * @api pro
     */
    public function unavailable_here(string $name): ?\WP_Error
    {
        $entry = $this->site_checks[ $name ] ?? null;
        if (null === $entry || ! self::tier_permitted($entry['tier'])) {
            return null;
        }
        $refusal = ( $entry['check'] )();

        return $refusal instanceof \WP_Error ? $refusal : null;
    }

    /**
     * For a caller holding execute()'s ability_invalid_permissions answer:
     * the same code, with the message and data of the refusal the check
     * inside that execute() found, when it found one. Anything else is
     * returned unchanged.
     *
     * @param mixed $result What execute() returned.
     * @return mixed
     * @api pro
     */
    public static function explain_denial(string $name, $result)
    {
        if (! $result instanceof \WP_Error || 'ability_invalid_permissions' !== $result->get_error_code()) {
            return $result;
        }
        $kept = self::$refusals[ $name ] ?? null;
        if (null === $kept || ! $kept['in_execute']) {
            return $result;
        }
        $data = $kept['error']->get_error_data();

        return new \WP_Error(
            'ability_invalid_permissions',
            $kept['error']->get_error_message(),
            [ 'refusal' => $kept['error']->get_error_code() ] + (is_array($data) ? $data : [])
        );
    }

    /**
     * The refusal for a caller who lacks the capability a tool (or, for a
     * dispatcher pair, the op the input names) needs (issue #875): the
     * adapter shows only a WP_Error's message, so without this the client
     * sees a bare "Permission denied". Null when the capability is held, so
     * every other denial (governance, scope, tier) stays as it was. Names
     * the capability and the roles that carry it, nothing about the user.
     *
     * @param array<string, mixed> $input
     */
    private static function capability_refusal(Ability $a, array $input): ?\WP_Error
    {
        if (! self::ability_permitted($a)) {
            return null;
        }
        $capability = $a->capability;
        $operation  = '';
        if (null !== $a->op_capability && is_string($input['operation'] ?? null)) {
            $op_cap = ($a->op_capability)($input);
            if (null !== $op_cap && ! current_user_can($op_cap)) {
                $capability = $op_cap;
                $operation  = $input['operation'];
            }
        }
        if ('' === $operation && current_user_can($capability)) {
            return null;
        }

        $tool  = str_replace('/', '-', $a->name);
        $roles = [];
        // Role names only for a logged-in caller, never an anonymous one.
        foreach (is_user_logged_in() ? wp_roles()->roles : [] as $role) {
            if (! empty($role['capabilities'][ $capability ])) {
                $roles[] = translate_user_role($role['name']);
            }
        }
        $shown = [] === $roles ? '' : sprintf(' (roles with it: %s)', implode(', ', array_slice($roles, 0, 4)));

        $message = '' === $operation
            ? sprintf('%1$s requires the "%2$s" capability%3$s. Ask a site administrator for a role that has it.', $tool, $capability, $shown)
            : sprintf('Operation "%1$s" of %2$s requires the "%3$s" capability%4$s. Ask a site administrator for a role that has it.', $operation, $tool, $capability, $shown);

        $data = [ 'status' => 403, 'reason' => 'capability', 'capability' => $capability, 'tool' => $tool ];
        if ('' !== $operation) {
            $data['operation'] = $operation;
        }

        $unavailable = new Unavailable('capability_missing', '', 'Ask a site administrator for a role that has the capability.', [ 'admin_url' => admin_url('users.php') ]);
        return $unavailable->attach(new \WP_Error('operation_denied', $message, $data));
    }

    /**
     * Test seam: per plugin slug an ability requires (Ability::$requires),
     * stands in for whether that plugin is loaded. Every tool that needs a
     * plugin declares it there (wordpress-mcp#1114); the per-domain list
     * this replaced is gone. Integration dispatcher pairs answer
     * integration_unavailable themselves, and Elementor tools that only read
     * stored data need no plugin at all.
     *
     * @var array<string, bool>
     */
    private static array $plugin_loaded_for_tests = [];

    /** @api pro */
    public static function set_plugin_loaded_for_tests(string $domain, ?bool $loaded): void
    {
        if (! defined('WPMCP_TESTING') || ! WPMCP_TESTING) {
            return;
        }
        if (null === $loaded) {
            unset(self::$plugin_loaded_for_tests[ $domain ]);
            return;
        }
        self::$plugin_loaded_for_tests[ $domain ] = $loaded;
    }

    /** @api pro */
    public static function set_woocommerce_loaded_for_tests(?bool $loaded): void
    {
        self::set_plugin_loaded_for_tests('woocommerce', $loaded);
    }

    /**
     * The first plugin $a->requires names that is not loaded, as its slug
     * and name, or null (wordpress-mcp#1114). A requires['class'] or
     * requires['function'] decides whether the plugin is loaded, so a Pro
     * edition or fork that installs under another slug and defines the same
     * API counts; without one, the slug must be active.
     *
     * @return array{slug: string, name: string}|null
     */
    private static function unloaded_requirement(Ability $a): ?array
    {
        $plugins = is_array($a->requires['plugin'] ?? null) ? $a->requires['plugin'] : [];
        foreach ($plugins as $slug => $name) {
            $slug = (string) $slug;
            if (! self::requirement_loaded($a, $slug)) {
                return [ 'slug' => $slug, 'name' => is_scalar($name) ? (string) $name : $slug ];
            }
        }
        return null;
    }

    /**
     * Whether the plugin $slug, which $a requires, is loaded. Read by
     * Availability::explain() too, so the explanation and the refusal agree.
     * @api pro
     */
    public static function requirement_loaded(Ability $a, string $slug): bool
    {
        return self::requires_loaded($a->requires, $slug);
    }

    /**
     * requirement_loaded() for a requires list with no Ability, so a screen
     * that speaks for a group of tools asks the same question they do
     * (Stage_First_Step and the Elementor write tools, wpmcp-pro#1093).
     *
     * @param array<mixed> $requires
     * @api pro
     */
    public static function requires_loaded(array $requires, string $slug): bool
    {
        if (isset(self::$plugin_loaded_for_tests[ $slug ])) {
            return self::$plugin_loaded_for_tests[ $slug ];
        }
        $class    = $requires['class'] ?? null;
        $function = $requires['function'] ?? null;
        if (is_string($class) && '' !== $class) {
            return class_exists($class);
        }
        if (is_string($function) && '' !== $function) {
            return function_exists($function);
        }
        return 'active' === Availability::plugin_state($slug);
    }

    /**
     * Kept for the Pro API: no domain depends on a plugin any more, since
     * each tool declares its plugin in requires (wordpress-mcp#1675). Use
     * missing_plugin().
     * @api pro
     */
    public static function missing_domain_plugin(string $domain): ?string
    {
        unset($domain);
        return null;
    }

    /**
     * The plugin $a's requires names, by name, when it is not loaded, or
     * null (issue #629: the availability report names it; #1114).
     * @api pro
     */
    public static function missing_plugin(Ability $a): ?string
    {
        return self::unloaded_requirement($a)['name'] ?? null;
    }

    /**
     * The refusal for a tool whose plugin is not active (issue #631), or
     * null when the plugin is loaded or the tool needs none. Asked twice:
     * after a permission denial, because a plugin never installed leaves no
     * capability and "Permission denied" points at the wrong fix; and before
     * every callback, because a deactivated plugin (WooCommerce) leaves its
     * capabilities on the administrator role, so the permission check passes
     * and the callback would call functions that are not there. It never
     * allows anything. The plugin comes from $a->requires.
     */
    private static function plugin_missing(Ability $a): ?\WP_Error
    {
        $missing = self::unloaded_requirement($a);
        if (null === $missing) {
            return null;
        }
        $unavailable = new Unavailable('plugin_missing', '', 'A site administrator installs and activates the plugin.', [ 'admin_url' => admin_url('plugins.php') ]);
        $refusal     = $a->requires['refusal'] ?? null;
        if (is_string($refusal) && '' !== $refusal && 'plugin_missing' !== $refusal) {
            // The code and message the tool's handler answered before its
            // check moved onto requires (wordpress-mcp#1672).
            return $unavailable->attach(new \WP_Error($refusal, sprintf('%s is not active on this site.', $missing['name']), [ 'status' => 403, 'plugin' => $missing['slug'] ]));
        }

        return $unavailable->attach(new \WP_Error(
            'plugin_missing',
            sprintf(
                '%1$s is not active on this site, so %2$s cannot run. Install and activate %1$s, then try again.',
                $missing['name'],
                $a->name
            ),
            [ 'status' => 403, 'plugin' => $missing['slug'] ]
        ));
    }

    /**
     * plugin_missing() for callers outside the Registrar (issue #627): the
     * refusal when a plugin the ability requires is not loaded, or null.
     * @api pro
     */
    public static function domain_plugin_missing(Ability $a): ?\WP_Error
    {
        return self::plugin_missing($a);
    }

    /**
     * wp_ability_invoked (WordPress 7.1): the next permission check for
     * $name is the one inside execute(). See is_permitted().
     *
     * @param mixed $name The ability name.
     * @api pro
     */
    public static function note_invoked($name): void
    {
        self::$invoked[ (string) $name ] = true;
    }

    /**
     * Runs $probe with audit rows suppressed, for a caller that must ask the
     * full permission path (the registered permission_callback and core's
     * wp_ability_permission_result filter, which would_permit() does not
     * reach) about a call nobody is making. The handshake summary (issue
     * #733) is one: it asks whether the connecting client could call
     * get-site-context, and recording that as a call wrote a row, and so
     * rewrote the whole audit option, on every initialize and
     * server/discover.
     *
     * @template T
     * @param callable(): T $probe
     * @return T
     * @api pro
     */
    public static function quietly(callable $probe)
    {
        self::$quiet++;
        try {
            return $probe();
        } finally {
            self::$quiet--;
        }
    }

    /**
     * The same decision as is_permitted(), without writing an audit row.
     *
     * For callers that need to know what a caller COULD run rather than
     * running it: the in-admin chat (issue #73) builds its advertised tool
     * inventory from this, and asking is_permitted() for every ability on
     * every turn would push a few hundred synthetic rows into a 500-row
     * audit log. It is the same predicate, not a parallel one, so the
     * inventory cannot drift from what execution then enforces; execution
     * itself still goes through is_permitted() and is audited as always.
     *
     * @param array<string, mixed> $input As for is_permitted().
     * @api pro
     */
    public function would_permit(Ability $a, array $input = []): bool
    {
        return null === $this->denial_reason($a, $input);
    }

    /**
     * Null when the ability is permitted for the current caller, otherwise
     * the audit reason ('tier', 'capability_missing:<cap>', 'governance_disabled', 'identity_scope',
     * 'private-post' for an input naming a plugin-private post or post type,
     * 'post-capability' for a post the caller may not read, edit or delete,
     * 'protected-post' for password-protected content the caller may not
     * see, 'object-capability' for a term, user, comment, order or entry,
     * 'memory-block:<id>' for a project-memory denial, 'insufficient_scope'
     * for a non-read ability called over a read-only OAuth connection).
     *
     * @param array<string, mixed> $input
     */
    private function denial_reason(Ability $a, array $input): ?string
    {
        // The OAuth access level (issue #454) comes first: a read-only
        // connection may run read abilities only, whatever its user could
        // otherwise do. Keyed on the registered operation, so no ability
        // can opt out. An identity-bound connection is narrowed below, by
        // is_within_identity_scope(), through the wpmcp_current_identity
        // filter.
        if (null !== Client_Access::denial($a)) {
            return 'insufficient_scope';
        }

        if (! self::ability_permitted($a)) {
            return 'tier';
        }
        if (! current_user_can($a->capability)) {
            return 'capability_missing:' . $a->capability;
        }
        if (! Governance::is_ability_enabled($a)) {
            return 'governance_disabled';
        }
        if (! Governance::is_within_identity_scope($a)) {
            return 'identity_scope';
        }

        // Every post and post type the input names: plugin-private and
        // non-public types the caller may not reach, and core's per-post
        // meta capability (read_post, edit_post, delete_post) for the
        // ability's operation. One check here instead of one per tool.
        $post_denial = Content_Guard::input_denial($a, $input);
        if (null !== $post_denial) {
            return $post_denial;
        }

        // The objects an integration pack op names inside its args, which
        // the keys above never see (issue #450): the same per-object rule.
        if (null !== $a->objects) {
            $object_denial = Object_Guard::denial((array) ($a->objects)($input));
            if (null !== $object_denial) {
                return $object_denial;
            }
        }

        $rule = Memory_Guard::blocking_rule($a, $input);
        if (null !== $rule) {
            return 'memory-block:' . (int) $rule['id'];
        }

        return null;
    }

    /**
     * @return Ability[]
     *
     * @api pro
     */
    public function all(): array
    {
        return array_values($this->abilities);
    }

    /**
     * The full declared surface: every ability register() was handed,
     * including ones the tier gate or governance then dropped. Display-only
     * (the ability grid, issue #78) - nothing here is registered with the
     * Abilities API or reachable over MCP unless it also passed the gates
     * into all().
     *
     * It is a superset of what any one screen shows: the grid narrows it by
     * tier through tier_permitted() (issue #161) and keeps only the
     * governance-disabled rows, which are the ones an admin can act on.
     *
     * @return Ability[]
     * @api pro
     */
    public function declared(): array
    {
        return array_values($this->declared);
    }

    /**
     * One ability by name, whether registered, declared but not registered
     * (tier, governance) or held for its plugin; null when this registrar
     * never saw it. Grants nothing: for reading what an ability declares,
     * such as its opt-in gate (Opt_In_Gates, wordpress-mcp#1673).
     * @api pro
     */
    public function find(string $name): ?Ability
    {
        return $this->abilities[ $name ] ?? $this->declared[ $name ] ?? $this->held_for_plugin[ $name ]['ability'] ?? null;
    }

    /**
     * Look up one registered ability by name. Used by the meta-tools
     * (issue #79): list-tools/get-tool-schema read the registered contract,
     * and call-tool allowlists dispatch to wpmcp's own surface with it.
     * @api pro
     */
    public function get(string $name): ?Ability
    {
        return $this->abilities[ $name ] ?? null;
    }

    /**
     * The refusal for a name that is not registered because it is a Pro
     * tool and this install has no active license (issue #631), or null
     * when that is not the reason. Lets the meta-tools say "needs WPMCP
     * Pro" instead of "no tool by that name", with the same upgrade offer
     * the admin banner carries (Pro_Refusal). On the free zip, which carries
     * no Pro code, a Pro tool is not declared at all and is known by name
     * from the build (Pro_Catalog, issue #628), so it says WPMCP Pro is not
     * installed. Grants nothing: the tool is still unregistered and
     * unreachable.
     * @api pro
     */
    public function pro_required(string $name): ?\WP_Error
    {
        $declared = $this->declared[ $name ] ?? $this->held_for_plugin[ $name ]['ability'] ?? null;
        $not_here = null === $declared && ! isset($this->abilities[ $name ]) && $this->pro_catalog()->has($name);
        if (! $not_here && (null === $declared || isset($this->abilities[ $name ]) || self::ability_permitted($declared))) {
            return null;
        }

        $upgrade     = Pro_Refusal::upgrade_url();
        $unavailable = new Unavailable('pro_required', '', 'The account owner switches this site to an edition of WPMCP that includes it.', [ 'admin_url' => admin_url('admin.php?page=wpmcp') ]);
        return $unavailable->attach(new \WP_Error(
            'pro_required',
            sprintf(
                $not_here
                    ? '"%s" is a WPMCP Pro tool, and WPMCP Pro is not installed on this site, so the tool is not available here. Install WPMCP Pro on this site to use it.'
                    : '"%s" is a WPMCP Pro tool, and this site has no active WPMCP Pro license, so the tool is not available here. Activate a WPMCP Pro license on this site to use it.',
                $name
            ) . Pro_Refusal::upgrade_sentence(),
            null === $upgrade ? [] : [ 'upgrade_url' => $upgrade ]
        ));
    }

    /**
     * Note an ability that is not registered because the plugin it works
     * with is not active (issue #790): a pair whose integration registers
     * only while its host plugin is loaded. $plugin names that plugin, or,
     * with $several, the plugins any one of which would do. $operations
     * names, for a dispatcher pair, the plugin each op needs (op name =>
     * ['name', 'several'], issue #815), so a refusal for one op names that
     * op's plugin rather than every plugin the pair works with.
     * $unknown_operation, given an op name, returns the pair's own
     * unknown_operation refusal for an op it does not define, else null
     * (issue #1036). Grants nothing.
     *
     * @param array<string, array{name: string, several: bool}> $operations
     * @api pro
     */
    public function hold_for_plugin(Ability $a, string $plugin, bool $several = false, array $operations = [], ?\Closure $unknown_operation = null): void
    {
        $this->held_for_plugin[ $a->name ] = [ 'ability' => $a, 'plugin' => $plugin, 'several' => $several, 'operations' => $operations, 'unknown_operation' => $unknown_operation ];
    }

    /**
     * Every ability held back because its plugin is not active (issue
     * #790), keyed by name, with the plugin to name. Read-only; for the
     * availability report (issue #629).
     *
     * @return array<string, array{ability: Ability, plugin: string, several: bool}>
     * @api pro
     */
    public function held(): array
    {
        $held = [];
        foreach ($this->held_for_plugin as $name => $entry) {
            $held[ $name ] = [ 'ability' => $entry['ability'], 'plugin' => $entry['plugin'], 'several' => $entry['several'] ];
        }
        return $held;
    }

    /**
     * The refusal for a name that is not registered because its plugin is
     * not active (issue #790), or null when that is not the reason. Names
     * the plugin to activate instead of claiming no such tool exists. A
     * tool this install's tier cannot run is left to the tier refusal,
     * since activating the plugin alone would not bring it back. When
     * $arguments name an 'operation' whose plugin the pair declared, the
     * refusal names that op's plugin (issue #815). Grants nothing: the
     * tool stays unregistered and unreachable.
     *
     * @param array<string, mixed> $arguments the call's arguments, if any
     * @api pro
     */
    public function plugin_inactive(string $name, array $arguments = []): ?\WP_Error
    {
        $held = $this->held_for_plugin[ $name ] ?? null;
        if (null === $held || isset($this->abilities[ $name ]) || ! self::ability_permitted($held['ability'])) {
            return null;
        }

        $plugins_url = admin_url('plugins.php');
        $operation   = is_string($arguments['operation'] ?? null) ? $arguments['operation'] : '';
        // Issue #1036: an op the pair does not define is unknown, as it is
        // while the pair is registered, rather than a reason to install a
        // plugin. Only for a caller holding the pair's capability, so one
        // who could not run it learns no op list.
        $unknown = $held['unknown_operation'] ?? null;
        if ('' !== $operation && null !== $unknown && current_user_can($held['ability']->capability)) {
            $refusal = $unknown($operation);
            if (is_array($refusal) && isset($refusal['error']['code'])) {
                return new \WP_Error((string) $refusal['error']['code'], (string) $refusal['error']['message'], (array) ($refusal['error']['data'] ?? []));
            }
        }

        $host        = '' === $operation ? null : ( $held['operations'][ $operation ] ?? null );
        if (null !== $host) {
            $message = $host['several']
                ? sprintf(
                    'Op "%1$s" of %2$s works with %3$s, and none of them is active on this site, so it cannot run. Install and activate one of them (%4$s), then reconnect the MCP client so it reloads its tool list.',
                    $operation,
                    $name,
                    $host['name'],
                    $plugins_url
                )
                : sprintf(
                    '%1$s is not active on this site, so op "%2$s" of %3$s cannot run. Install and activate %1$s (%4$s), then reconnect the MCP client so it reloads its tool list.',
                    $host['name'],
                    $operation,
                    $name,
                    $plugins_url
                );

            return ( new Unavailable('plugin_missing', '', 'A site administrator installs and activates the plugin, then the MCP client reconnects.', [ 'admin_url' => $plugins_url ]) )
                ->attach(new \WP_Error('plugin_missing', $message, [ 'plugin' => $host['name'], 'operation' => $operation, 'plugins_url' => $plugins_url ]));
        }

        $message = $held['several']
            ? sprintf(
                'None of the plugins %1$s works with is active on this site (%2$s), so %1$s cannot run. Install and activate one of them (%3$s), then reconnect the MCP client so it reloads its tool list.',
                $name,
                $held['plugin'],
                $plugins_url
            )
            : sprintf(
                '%1$s is not active on this site, so %2$s cannot run. Install and activate %1$s (%3$s), then reconnect the MCP client so it reloads its tool list.',
                $held['plugin'],
                $name,
                $plugins_url
            );

        return ( new Unavailable('plugin_missing', '', 'A site administrator installs and activates the plugin, then the MCP client reconnects.', [ 'admin_url' => $plugins_url ]) )
            ->attach(new \WP_Error('plugin_missing', $message, [ 'plugin' => $held['plugin'], 'plugins_url' => $plugins_url ]));
    }

    /**
     * plugin_inactive() for an advertised MCP tool name (wpmcp-plugin-data-write)
     * rather than an ability name, for the transports that see only the
     * tool name (issue #876). Null when no held pair has that tool name.
     *
     * @param array<string, mixed> $arguments the call's arguments, if any
     * @api pro
     */
    public function plugin_inactive_for_tool(string $tool_name, array $arguments = []): ?\WP_Error
    {
        foreach (array_keys($this->held_for_plugin) as $name) {
            if (Stdio_Transport::tool_name($name) === $tool_name) {
                return $this->plugin_inactive($name, $arguments);
            }
        }
        return null;
    }

    /**
     * The refusal for an advertised MCP tool name that this site declares
     * but does not register for this connection (issue #628): a tool outside
     * the edition this site runs (declared, or known by name from the build
     * on a copy that carries none of its code), one governance switched off,
     * one held back because its plugin is not active, or one a site check
     * refuses (check_site()). Null when nothing declares the name, or it is
     * registered. The transports answer a direct
     * call with it as a tool error, so only a name nothing declares is
     * unknown. Grants nothing.
     *
     * @param array<mixed> $arguments the call's arguments, if any
     * @api pro
     */
    public function hidden_for_tool(string $tool_name, array $arguments = []): ?\WP_Error
    {
        $arguments = array_filter($arguments, 'is_string', ARRAY_FILTER_USE_KEY);
        foreach (array_merge(array_keys($this->declared + $this->held_for_plugin), $this->pro_catalog()->names()) as $name) {
            if (isset($this->abilities[ $name ]) || Stdio_Transport::tool_name($name) !== $tool_name) {
                continue;
            }
            return $this->pro_required($name) ?? $this->governance_disabled($name) ?? $this->plugin_inactive($name, $arguments);
        }
        foreach (array_keys($this->site_checks) as $name) {
            if (! isset($this->abilities[ $name ]) && Stdio_Transport::tool_name($name) === $tool_name) {
                return $this->unavailable_here($name);
            }
        }
        return null;
    }

    /**
     * The refusal for a name that is declared but not registered because
     * governance switched it off (issue #772), or null when that is not
     * the reason. Names the layer that decided (an ability, domain or
     * operation toggle, or one of the wpmcp_*_enabled filters) and where
     * to switch it back on, instead of the "not registered" answer an
     * unknown name gets. Grants nothing: the tool stays unregistered.
     * @api pro
     */
    public function governance_disabled(string $name): ?\WP_Error
    {
        $declared = $this->declared[ $name ] ?? null;
        if (null === $declared || isset($this->abilities[ $name ]) || ! self::ability_permitted($declared)) {
            return null;
        }
        $layer = Governance::explain($declared)['layer'];
        if (null === $layer) {
            return null;
        }

        [ $dimension, $kind ] = explode('_', $layer, 2);
        $key                  = 'ability' === $dimension ? $name : $declared->{$dimension};
        if ('toggle' === $kind) {
            $cause = sprintf('the %s toggle for "%s" is off', $dimension, $key);
            $fix   = 'An administrator can switch it back on under WPMCP > Abilities in wp-admin, or with wpmcp/update-governance-settings.';
        } else {
            $cause = sprintf('the wpmcp_%s_enabled filter on this site switches off "%s"', $dimension, $key);
            $fix   = 'An administrator or developer has to change that filter in the site code before it can be used.';
        }

        $unavailable = 'toggle' === $kind
            ? new Unavailable('disabled_by_admin', '', 'A site administrator switches it back on under WPMCP > Abilities.', [ 'admin_url' => admin_url('admin.php?page=wpmcp-abilities') ])
            : new Unavailable('disabled_by_code', '', 'A site developer changes the governance filter in the site code.');

        return $unavailable->attach(new \WP_Error(
            'governance_disabled',
            sprintf('"%s" is registered on this site but disabled by governance: %s. %s', $name, $cause, $fix),
            [ 'layer' => $layer, 'dimension' => $dimension, 'key' => $key ]
        ));
    }

    /**
     * Record a governance-decision outcome to Governance_Audit_Log. Wrapped
     * in a try/catch so a logging failure (e.g. an option-write error) can
     * never turn an otherwise-successful permission check into a fatal
     * error; the allow/deny decision itself is always returned regardless
     * of whether this succeeds.
     */
    private function record_audit(Ability $a, bool $allowed, string $reason = ''): void
    {
        try {
            $identity = Identity_Context::current() ?? 'none';
            Governance_Audit_Log::record($a->name, $identity, $allowed, $reason);
        } catch (\Throwable $e) {
            // Auditing must never break the permission check it is observing.
        }
    }

    /**
     * Wraps an ability's handler with a rate-limit check that runs BEFORE the
     * real tool, and records the outcome of every call that gets past it. The
     * permission_callback contract (capability + Governance) is untouched;
     * this only sits in front of execute_callback, so a client over budget
     * never reaches the tool at all. The budget is a single counter per client
     * shared across every ability (Rate_Limiter::check() keys only on client
     * identity, not on ability name), matching "global per-client counter
     * across all abilities".
     *
     * Because every ability passes through this single choke point, the
     * outcome log (issue #134) covers reads as well as writes with no
     * per-tool changes: a throttled call, a WP_Error return, a thrown
     * exception and a success all leave exactly one row.
     */
    private function throttled(Ability $a): callable
    {
        return function (...$args) use ($a) {
            $client = Rate_Limiter::client_key();
            $status = Rate_Limiter::check($client);
            if (! $status['allowed']) {
                $refusal = Availability::rate_limited($a, $status['retry_after'], $status['limit'], $status['window']);
                $error   = new \WP_Error(
                    'wpmcp_rate_limited',
                    $refusal->message . ' ' . $refusal->action,
                    [
                        'retry_after' => $status['retry_after'],
                        'remaining'   => $status['remaining'],
                    ]
                );
                $refusal->attach($error);
                $this->record_outcome($a, $client, $error, 0, $args, null);
                return $error;
            }

            // A tool whose plugin is not active never reaches its callback
            // (issue #631), whatever the permission check decided.
            $missing = self::plugin_missing($a);
            if (null !== $missing) {
                $this->record_outcome($a, $client, $missing, 0, $args, null);
                return $missing;
            }

            // A write tool refuses a key its schema does not declare before
            // its handler runs (issue #1271): dry_run sent to a tool without
            // one must not become a real write.
            $undeclared = self::undeclared_args_refusal($a, $args[0] ?? null);
            if (null !== $undeclared) {
                $this->record_outcome($a, $client, $undeclared, 0, $args, null);
                return $undeclared;
            }

            // A revision's id would change the post it belongs to, unchecked.
            $revision = \WPMCP\Safety\Revision_Target::call_refusal($a, isset($args[0]) && is_array($args[0]) ? $args[0] : []);
            if (null !== $revision) {
                $this->record_outcome($a, $client, $revision, 0, $args, null);
                return $revision;
            }

            // Bracket the call rather than resetting the context, so a tool
            // that dispatches another tool cannot steal this call's undo point.
            $mark    = Operation_Context::mark();
            $started = microtime(true);
            if (0 === self::$depth++) {
                ++self::$call_id;
                Own_Changes::begin();
            }
            \WPMCP\Safety\Live_Post_Guard::enter($a->name, $a->read_only_hint);
            try {
                // Guarded: a handler that throws inside an in-process REST
                // request, or leaves a source pushed, cannot leave it on
                // Call_Source's stack for the rest of the request (2.3.0).
                $handler = $a->handler;
                $result  = \WPMCP\Governance\Call_Source::guard(static fn () => is_callable($handler) ? $handler(...$args) : throw new \LogicException('The handler of ' . $a->name . ' is not callable.'));
                if (1 === self::$depth && ! is_wp_error($result)) {
                    /**
                     * Filters an outermost tool call's successful result
                     * while the call is still current, so follow-up work
                     * on what it did stays part of it (issue #432).
                     *
                     * @param mixed  $result The handler's result.
                     * @param string $name   The ability name.
                     * @param array  $input  The call's arguments.
                     */
                    $result = apply_filters('wpmcp_tool_result', $result, $a->name, isset($args[0]) && is_array($args[0]) ? $args[0] : []);
                }
            } catch (\WPMCP\Safety\Post_Write_Refused $e) {
                // Another user is editing the post (issue #452), or the write
                // would change a theme layout's code (#893): a refusal the
                // caller can act on, returned as its WP_Error.
                $result = $e->error();
            } catch (\Throwable $e) {
                if ($e instanceof Confirmation_Required) {
                    // Typed here, wrapped by core past this point (issue #387).
                    Confirmation_Required::observe($e);
                }
                // A failed write still leaves a snapshot behind, so the row
                // keeps its undo point, and the row keeps the real exception
                // class, which the WP_Error below no longer carries.
                $this->record_outcome(
                    $a,
                    $client,
                    $e,
                    self::elapsed_ms($started),
                    $args,
                    Operation_Context::since($mark)
                );
                // Returned, not re-thrown (issue #612). WordPress 7.1 turns
                // anything a callback throws into this same WP_Error inside
                // WP_Ability, but 6.9 has no such catch: there the exception
                // left execute(), the MCP Adapter answered with an opaque
                // JSON-RPC "Failed to execute tool" and the client never saw
                // the reason. Building core 7.1's error here gives every
                // supported WordPress the same outcome.
                return self::exception_error($a, $e);
            } finally {
                \WPMCP\Safety\Live_Post_Guard::leave();
                if (0 === --self::$depth) {
                    Creation_Targets::settle();
                    Own_Changes::settle($a->name, $mark);
                }
            }

            // A write recorded under its connection's automatic session
            // (wpmcp-pro#597) says which, so the AI can undo it with
            // rollback-session (wpmcp-pro#598).
            $session = Operation_Context::session_of(Operation_Context::since($mark)) ?? '';
            $report  = 0 === self::$depth && str_starts_with($session, Session_Id::CONNECTION_PREFIX);
            if ($report && is_array($result) && ! array_key_exists('session_id', $result)) {
                $result['session_id'] = $session;
            }

            $this->record_outcome(
                $a,
                $client,
                $result,
                self::elapsed_ms($started),
                $args,
                Operation_Context::since($mark)
            );
            return $result;
        };
    }

    /**
     * The invalid_args refusal for top-level arguments a write tool's input
     * schema does not declare (issue #1271), or null. The same rule as the
     * dispatcher ops (issue #956): a schema that states
     * additionalProperties or patternProperties itself, or lists no
     * properties at all, decides for itself and is left alone, and keys
     * listed in a top-level oneOf, anyOf or allOf branch count as declared.
     * Read-only tools are not checked, so a stray key on a read still
     * answers as before.
     *
     * @param mixed $input The call's arguments.
     * @api pro
     */
    public static function undeclared_args_refusal(Ability $a, mixed $input): ?\WP_Error
    {
        $schema = $a->input_schema;
        if ($a->read_only_hint || ! is_array($input) || [] === $input) {
            return null;
        }
        if (array_key_exists('additionalProperties', $schema) || isset($schema['patternProperties']) || ! isset($schema['properties'])) {
            return null;
        }

        $allowed = array_map('strval', array_keys((array) $schema['properties']));
        foreach ([ 'oneOf', 'anyOf', 'allOf' ] as $combinator) {
            foreach ((array) ($schema[ $combinator ] ?? []) as $branch) {
                $allowed = array_merge($allowed, array_map('strval', array_keys((array) (((array) $branch)['properties'] ?? []))));
            }
        }
        $allowed = array_values(array_unique($allowed));
        $unknown = array_values(array_diff(array_map('strval', array_keys($input)), $allowed));
        if ([] === $unknown) {
            return null;
        }

        return Unavailable::undeclared_args($unknown, $allowed)->attach(new \WP_Error(
            'invalid_args',
            sprintf(
                'Tool "%s" does not take %s. %s Nothing was changed.',
                Tool_Exposure::tool_name($a->name),
                implode(', ', $unknown),
                [] === $allowed ? 'It takes no arguments.' : sprintf('It takes %s.', implode(', ', $allowed))
            ),
            [
                'tool'    => Tool_Exposure::tool_name($a->name),
                'unknown' => $unknown,
                'allowed' => $allowed,
            ]
        ));
    }

    /**
     * The WP_Error a thrown exception becomes. This wrapper catches what a
     * callback throws before core 7.1's own catch in WP_Ability can, so the
     * outcome is the same on every supported WordPress (issue #612).
     *
     * The message is plain text (issue #724). An MCP tool error is not
     * HTML, and tools escape the names they put into exception messages
     * (the WordPress coding standards ask for it), so this decodes those
     * entities rather than adding more: a refusal reaches the client as
     * "wpmcp_db_write_audit_log", not &quot;wpmcp_db_write_audit_log&quot;.
     * Whatever prints a message into wp-admin escapes it there.
     *
     * An expected refusal (any \Exception: the tools throw
     * InvalidArgumentException, RuntimeException and their subclasses on
     * purpose) carries only its own message (issue #631). The core-style
     * "callback threw an exception" prefix made a clear refusal read like a
     * crash. A PHP engine error (\Error, such as a TypeError) is a real
     * crash, so it keeps the prefix. An Opt_In_Required refusal gets the
     * opt_in_required code, with its filter in the data and the
     * unavailability contract (issue #628). A Refused exception is the
     * WP_Error it carries, with its own reason code (issue #1269);
     * everything else keeps ability_callback_exception.
     */
    private static function exception_error(Ability $a, \Throwable $e): \WP_Error
    {
        $message = self::plain_text($e->getMessage());

        if (! $e instanceof \Exception) {
            return new \WP_Error(
                'ability_callback_exception',
                sprintf(
                    /* translators: 1: Ability name, 2: Exception message. */
                    __('Ability "%1$s" callback threw an exception: %2$s', 'wpmcp'),
                    $a->name,
                    $message
                )
            );
        }

        if ($e instanceof Opt_In_Required) {
            return $e->refusal($message);
        }

        if ($e instanceof Refused) {
            return $e->error();
        }

        return new \WP_Error('ability_callback_exception', $message);
    }

    /**
     * A message as plain text for the MCP wire (issue #724): the HTML
     * special characters esc_html() encodes, decoded once, so a message a
     * tool escaped reads as it was written.
     * @api pro
     */
    public static function plain_text(string $message): string
    {
        return wp_specialchars_decode($message, ENT_QUOTES);
    }

    private static function elapsed_ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }

    /**
     * Append one Request_Log row for a finished (or throttled) call. Wrapped
     * in a try/catch for the same reason as record_audit(): observability must
     * never turn a working tool call into a failure.
     *
     * @param mixed        $outcome The handler's return value, or the Throwable it threw.
     * @param array<mixed> $args    Positional handler arguments, as passed by the Abilities API.
     */
    private function record_outcome(
        Ability $a,
        string $client,
        $outcome,
        int $duration_ms,
        array $args,
        ?string $operation_id
    ): void {
        try {
            $entry = [
                'tool'        => $a->name,
                'client'      => $client,
                'ok'          => true,
                'duration_ms' => $duration_ms,
                'args'        => isset($args[0]) && is_array($args[0]) ? $args[0] : [],
                'secret_args' => Request_Log::secret_fields($a->input_schema),
            ];

            if ($outcome instanceof \Throwable) {
                $parts          = explode('\\', get_class($outcome));
                $entry['ok']            = false;
                $entry['error_code']    = 'exception:' . end($parts);
                $entry['error_message'] = $outcome->getMessage();
            } elseif (is_wp_error($outcome)) {
                $entry['ok']            = false;
                $entry['error_code']    = (string) $outcome->get_error_code();
                $entry['error_message'] = (string) $outcome->get_error_message();
            }

            // Tools that report their own operation_id (the Safe_Mutation
            // return shape) are honored as a fallback for any write that does
            // not route through Safe_Mutation itself.
            if (null === $operation_id && is_array($outcome) && ! empty($outcome['operation_id'])) {
                $operation_id = (string) $outcome['operation_id'];
            }
            $entry['operation_id'] = (string) $operation_id;

            Request_Log::record($entry);
        } catch (\Throwable $e) {
            // Logging must never break the call it is observing.
        }
    }
}
