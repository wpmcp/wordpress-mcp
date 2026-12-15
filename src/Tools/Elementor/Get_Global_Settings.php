<?php

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read the active Elementor kit's global design tokens: system + custom
 * colors and typography, plus a settings_hash for chaining a guarded write
 * with update-global-colors / update-global-typography. Read-only.
 *
 * `analyze: true` adds the site-wide design-system report (wpmcp-pro#26,
 * Design_System_Analyzer), one page batch per call from `cursor`;
 * `format: "guide"` returns the compact text guide instead.
 */
class Get_Global_Settings
{
    public function handle(array $args)
    {
        $kit_id = Elementor_Kit_Data::active_kit_id();
        if ($kit_id <= 0) {
            return new \WP_Error('kit_not_found', 'No active Elementor kit was found.');
        }

        $cursor = $args['cursor'] ?? 0;
        $cursor = is_numeric($cursor) ? (int) $cursor : 0;
        if ('guide' === ($args['format'] ?? null)) {
            return ['kit_id' => $kit_id] + Design_System_Analyzer::guide($kit_id, $cursor);
        }
        if (true === ($args['analyze'] ?? false)) {
            return ['kit_id' => $kit_id] + Elementor_Kit_Data::view($kit_id) + [
                'settings_hash' => Elementor_Kit_Data::settings_hash($kit_id),
                'design_system' => Design_System_Analyzer::report($kit_id, $cursor),
            ];
        }

        return array_merge(
            ['kit_id' => $kit_id],
            Elementor_Kit_Data::view($kit_id),
            ['settings_hash' => Elementor_Kit_Data::settings_hash($kit_id)]
        );
    }
}
