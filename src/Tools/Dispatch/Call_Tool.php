<?php

namespace WPMCP\Tools\Dispatch;

use WPMCP\MCP\Registrar;
use WPMCP\MCP\Result_Limits;
use WPMCP\MCP\Result_Path;
use WPMCP\MCP\Tool_Exposure;
use WPMCP\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The compact-surface dispatcher (issue #79): invoke any wpmcp-registered
 * ability by name, so a client on the collapsed tools/list can still reach
 * the entire long tail.
 *
 * SECURITY MODEL - this class must never become a bypass:
 *
 *  - The ONLY invocation path is the registered WP_Ability's execute(),
 *    the exact same entry point the MCP adapter uses for a direct tool
 *    call. WP_Ability::execute() validates the input against the target's
 *    schema and runs the target's permission_callback - i.e.
 *    Registrar::is_permitted(): capability + live Governance + identity
 *    scope + the live pro-license re-check, with the decision audited under
 *    the TARGET ability's name - before the target's wrapped
 *    execute_callback runs (rate limiter, then the tool with its
 *    Safe_Mutation snapshot path). This class never touches an Ability's
 *    raw handler, so a dispatched invocation is permission- and
 *    safety-identical to a direct one by construction.
 *  - Dispatch is allowlisted to abilities in wpmcp's own Registrar. Another
 *    plugin's ability, however permissive, is not reachable through this
 *    tool: wpmcp only proxies the surface it registered itself.
 *  - The meta-tools themselves are not dispatchable (they are always
 *    directly exposed; refusing them keeps recursion out of the surface).
 *  - This shell is itself an ordinary registered ability, so Governance and
 *    identity narrowing apply to it too (AND-of-narrowing, no special
 *    bypass): an identity that should dispatch in compact mode must include
 *    the 'dispatch' domain and 'update' operation in its scope. Note that a
 *    dispatched call passes the rate limiter twice (once for this shell,
 *    once for the target) - the shared per-client budget is spent, never
 *    stretched, by dispatching.
 *
 * select (issue #1135) is applied to the result AFTER the target ran,
 * through Result_Path, so it needs no per-tool code and has no permission
 * impact: it only removes data the caller was already given. A malformed
 * path is refused before the target runs. A path that does not resolve on
 * the result is an error for a read-only target (calling it again is
 * safe); for any other target the unselected result is kept, under
 * `result`, next to `select_error`, so the outcome of a write is never
 * lost to a bad path.
 *
 * max_items and max_bytes (issue #1135) then cap what is left through
 * Result_Limits; a cut result says so and how to page for the rest.
 */
class Call_Tool
{
    public function handle(array $args)
    {
        $name = isset($args['name']) && is_string($args['name']) ? $args['name'] : '';
        if ('' === $name) {
            return new \WP_Error(
                'wpmcp_call_tool_invalid',
                'A tool name is required, e.g. {"name":"wpmcp/get-page","arguments":{"id":1}}. Use wpmcp/list-tools to discover names.'
            );
        }

        $arguments = isset($args['arguments']) && is_array($args['arguments']) ? $args['arguments'] : [];

        $select = self::select_paths($args);
        if ($select instanceof \WP_Error) {
            return $select;
        }
        $limits = Result_Limits::parse($args);
        if ($limits instanceof \WP_Error) {
            return $limits;
        }

        if (in_array($name, Tool_Exposure::META_ABILITIES, true)) {
            return new \WP_Error(
                'wpmcp_call_tool_meta',
                sprintf('"%s" is a meta-tool and always directly callable; it cannot be dispatched through call-tool.', $name)
            );
        }

        $registrar = Plugin::instance()->registrar();
        $target    = $registrar->get($name);
        if (null === $target) {
            // A tool this site cannot run as it stands (an Elementor 4
            // atomic tool on Elementor 3.x, wpmcp-pro#268) says why and
            // what would change that.
            $unavailable = $registrar->unavailable_here($name);
            if (null !== $unavailable) {
                return $unavailable;
            }
            // A tool governance switched off says so (issue #772).
            // A Pro tool on an unlicensed install says so (issue #631)
            // rather than claiming no such tool exists, and so does a tool
            // whose plugin is not active (issue #790).
            return $registrar->pro_required($name) ?? $registrar->governance_disabled($name) ?? $registrar->plugin_inactive($name, $arguments) ?? new \WP_Error(
                'wpmcp_call_tool_unknown',
                sprintf('No wpmcp tool named "%s" is registered on this site. Use wpmcp/list-tools to discover names.', $name)
            );
        }

        if (! function_exists('wp_get_ability') || ! function_exists('wp_has_ability')) {
            return new \WP_Error('wpmcp_call_tool_unavailable', 'The Abilities API is not available on this site.');
        }

        // wp_has_ability() first: wp_get_ability() on an unknown name raises
        // a _doing_it_wrong notice, and "known to the Registrar but missing
        // from the live registry" is a reachable state worth a clean error.
        $ability = wp_has_ability($name) ? wp_get_ability($name) : null;
        if (null === $ability) {
            return new \WP_Error(
                'wpmcp_call_tool_unavailable',
                sprintf('"%s" is not present in the live Abilities registry.', $name)
            );
        }

        // The full gate: input validation, the target's real
        // permission_callback (audited), rate limiting, and the tool's own
        // Safety behavior all run inside execute(). Its result - success
        // payload or WP_Error - is returned to the caller; a permission
        // denial carries the refusal naming what is missing (issue #875).
        // A missing expected_hash on an Elementor write is named as such.
        $result = Registrar::explain_invalid_input($name, Registrar::explain_denial($name, $ability->execute($arguments)), $arguments);

        return Result_Limits::apply($this->apply_select($result, $select, $target->read_only_hint), $limits[0], $limits[1]);
    }

    /**
     * The select paths, each checked for syntax before the target runs.
     *
     * @param array<mixed> $args call-tool arguments.
     * @return list<string>|\WP_Error
     */
    private static function select_paths(array $args): array|\WP_Error
    {
        if (! isset($args['select'])) {
            return [];
        }
        if (! is_array($args['select']) || [] === $args['select']) {
            return new \WP_Error('wpmcp_call_tool_invalid', 'select must be a non-empty list of paths, e.g. ["items[*].id","total"].');
        }

        $paths = [];
        foreach ($args['select'] as $path) {
            if (! is_string($path)) {
                return new \WP_Error('wpmcp_call_tool_invalid', 'Each select path must be a string, e.g. "items[*].id".');
            }
            $steps = Result_Path::parse($path);
            if ($steps instanceof \WP_Error) {
                return $steps;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * The result cut down to the select paths, keyed by path. Errors and
     * calls without select pass through unchanged.
     *
     * @param list<string> $select
     */
    private function apply_select(mixed $result, array $select, bool $read_only): mixed
    {
        if ([] === $select || $result instanceof \WP_Error) {
            return $result;
        }

        $selected = Result_Path::select($result, $select);
        if (! $selected instanceof \WP_Error) {
            return $selected;
        }
        if ($read_only) {
            return $selected;
        }

        return [
            'select_error' => $selected->get_error_message() . ' The tool ran; its full result is under result.',
            'result'       => $result,
        ];
    }
}
