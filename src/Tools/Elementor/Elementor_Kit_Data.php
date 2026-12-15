<?php

namespace WPMCP\Tools\Elementor;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Mutation_Failed;
use WPMCP\Safety\Rollback_Service;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Tools\Builders\Elementor_Cache;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read/write access to the active Elementor global Kit (design tokens).
 *
 * A kit is an ordinary post; its palette and typography live in the kit's
 * `_elementor_page_settings` meta (keys system_colors, custom_colors,
 * system_typography, custom_typography), stored as a plain array. Because it
 * is postmeta on the kit post, the existing post snapshot in
 * Safe_Mutation::run() already captures and restores it, so kit edits are
 * undoable via rollback-operation with no safety-core change.
 *
 * Reads come from the persisted meta (the source of truth for user overrides).
 * When a kit has never been customized the four Elementor system tokens are
 * filled from known defaults so an agent can always patch them by _id, which
 * keeps this decoupled from Elementor's runtime control-default merging.
 * @api pro
 */
class Elementor_Kit_Data
{
    /** Elementor's default kit palette (the four system color tokens). */
    private const DEFAULT_SYSTEM_COLORS = [
        ['_id' => 'primary', 'title' => 'Primary', 'color' => '#6EC1E4'],
        ['_id' => 'secondary', 'title' => 'Secondary', 'color' => '#54595F'],
        ['_id' => 'text', 'title' => 'Text', 'color' => '#7A7A7A'],
        ['_id' => 'accent', 'title' => 'Accent', 'color' => '#61CE70'],
    ];

    /** Genuine spacing tokens on the kit (gap between widgets, container padding). */
    private const SPACING_KEYS = ['space_between_widgets', 'container_padding'];

    /** Layout/breakpoint tokens: a content width and the responsive viewports. */
    private const LAYOUT_KEYS = [
        'container_width', 'viewport_lg', 'viewport_md',
        'page_title_selector', 'stretched_section_container', 'default_page_template',
    ];

    /**
     * Kit style groups by setting-key prefix (issue #848): Site Settings
     * buttons, form fields, images and lightbox, responsive and hover
     * variants included. custom_css is never in a group.
     */
    private const PREFIX_GROUPS = [
        'buttons'     => ['button_'],
        'form_fields' => ['form_field_', 'form_label_'],
        'images'      => ['image_'],
        'lightbox'    => ['global_image_lightbox', 'lightbox_'],
    ];

    /**
     * Elementor's breakpoints in its own order, with default value and
     * direction (Elementor\Core\Breakpoints\Manager::get_default_config()).
     */
    private const BREAKPOINTS = [
        'mobile'       => [767, 'max'],
        'mobile_extra' => [880, 'max'],
        'tablet'       => [1024, 'max'],
        'tablet_extra' => [1200, 'max'],
        'laptop'       => [1366, 'max'],
        'widescreen'   => [2400, 'min'],
    ];

    /** Elementor's four system typography tokens (font fields left for editing). */
    private const DEFAULT_SYSTEM_TYPOGRAPHY = [
        ['_id' => 'primary', 'title' => 'Primary'],
        ['_id' => 'secondary', 'title' => 'Secondary'],
        ['_id' => 'text', 'title' => 'Text'],
        ['_id' => 'accent', 'title' => 'Accent'],
    ];

    /** @api pro */
    public static function active_kit_id(): int
    {
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::instance()->kits_manager)) {
            $id = (int) \Elementor\Plugin::instance()->kits_manager->get_active_id();
            if ($id > 0 && get_post($id)) {
                return $id;
            }
        }

        $option = (int) get_option('elementor_active_kit');

        return ($option > 0 && get_post($option)) ? $option : 0;
    }

    /**
     * Raw persisted kit settings ([] when the kit has no overrides).
     *
     * @api pro
     */
    public static function settings(int $kit_id): array
    {
        $settings = get_post_meta($kit_id, '_elementor_page_settings', true);

        return is_array($settings) ? $settings : [];
    }

    /** @api pro */
    public static function settings_hash(int $kit_id): string
    {
        return hash('sha256', wp_json_encode(self::settings($kit_id)));
    }

    /**
     * Resolve the active kit and enforce the optimistic-lock guard shared by
     * every kit write: expected_hash must match the current settings_hash
     * (from get-global-settings), so a stale read is refused before any write.
     *
     * @return int|\WP_Error the kit post id.
     * @api pro
     */
    public static function guard(array $args)
    {
        $kit_id = self::active_kit_id();
        if ($kit_id <= 0) {
            return new \WP_Error('kit_not_found', 'No active Elementor kit was found.');
        }

        $expected = (string) ($args['expected_hash'] ?? '');
        if ('' === $expected) {
            return new \WP_Error(
                'missing_expected_hash',
                '"expected_hash" is required: read the kit with get-global-settings first and pass back its settings_hash.'
            );
        }

        if (! hash_equals(self::settings_hash($kit_id), $expected)) {
            return new \WP_Error(
                'stale_expected_hash',
                'Stale expected_hash: the kit changed since it was read. Nothing was written. '
                . 'Re-read with get-global-settings and retry.'
            );
        }

        return $kit_id;
    }

    /**
     * The palette/typography an agent should see: persisted overrides, with
     * the four system tokens filled from defaults when absent.
     * @api pro
     */
    public static function view(int $kit_id): array
    {
        $settings = self::settings($kit_id);

        return [
            'system_colors'     => self::with_system_defaults($settings['system_colors'] ?? [], self::DEFAULT_SYSTEM_COLORS),
            'custom_colors'     => array_values(is_array($settings['custom_colors'] ?? null) ? $settings['custom_colors'] : []),
            'system_typography' => self::with_system_defaults($settings['system_typography'] ?? [], self::DEFAULT_SYSTEM_TYPOGRAPHY),
            'custom_typography' => array_values(is_array($settings['custom_typography'] ?? null) ? $settings['custom_typography'] : []),
            'spacing'           => self::subset($settings, self::SPACING_KEYS),
            'layout'            => self::subset($settings, self::LAYOUT_KEYS),
            'buttons'           => self::prefixed($settings, self::PREFIX_GROUPS['buttons']),
            'form_fields'       => self::prefixed($settings, self::PREFIX_GROUPS['form_fields']),
            'images'            => self::prefixed($settings, self::PREFIX_GROUPS['images']),
            'lightbox'          => self::prefixed($settings, self::PREFIX_GROUPS['lightbox']),
            'breakpoints'       => self::active_breakpoints($kit_id),
        ];
    }

    /**
     * Every active breakpoint with its value and direction, custom ones
     * included (issue #850), resolved the way Elementor's breakpoints manager
     * does: the kit's active_breakpoints when additional custom breakpoints
     * are on, else mobile and tablet; a value the kit does not store is
     * Elementor's default.
     *
     * @return list<array{name:string, value:int, direction:string}>
     * @api pro
     */
    public static function active_breakpoints(int $kit_id): array
    {
        $settings = self::settings($kit_id);
        $active   = ['viewport_mobile', 'viewport_tablet'];

        $custom_on   = true;
        $plugin      = class_exists('\\Elementor\\Plugin') ? \Elementor\Plugin::instance() : null;
        $experiments = is_object($plugin) && isset($plugin->experiments) ? $plugin->experiments : null;
        if (is_object($experiments) && method_exists($experiments, 'is_feature_active')) {
            $custom_on = (bool) $experiments->is_feature_active('additional_custom_breakpoints');
        }
        if ($custom_on && is_array($settings['active_breakpoints'] ?? null)) {
            $active = array_values(array_filter($settings['active_breakpoints'], 'is_string'));
        }

        $out = [];
        foreach (self::BREAKPOINTS as $name => $config) {
            if (! in_array('viewport_' . $name, $active, true)) {
                continue;
            }
            $stored = $settings[ 'viewport_' . $name ] ?? null;
            $out[]  = [
                'name'      => $name,
                'value'     => is_numeric($stored) && (int) $stored > 0 ? (int) $stored : $config[0],
                'direction' => $config[1],
            ];
        }

        return $out;
    }

    /**
     * The stored settings whose key starts with one of $prefixes, plus their
     * global bindings under __globals__ when any (issue #848).
     *
     * @param array<array-key, mixed> $settings
     * @param list<string>            $prefixes
     * @return array<string, mixed>
     */
    private static function prefixed(array $settings, array $prefixes): array
    {
        $matches = static function (string $key) use ($prefixes): bool {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    return true;
                }
            }
            return false;
        };

        $group = [];
        foreach ($settings as $key => $value) {
            if (is_string($key) && $matches($key)) {
                $group[ $key ] = $value;
            }
        }

        $globals = is_array($settings['__globals__'] ?? null) ? $settings['__globals__'] : [];
        $bound   = [];
        foreach ($globals as $key => $value) {
            if (is_string($key) && $matches($key) && is_string($value) && '' !== $value) {
                $bound[ $key ] = $value;
            }
        }
        if ([] !== $bound) {
            $group['__globals__'] = $bound;
        }

        return $group;
    }

    /**
     * The current title of every system slot, keyed by _id, as the builder
     * shows it: the stored title when the user renamed a slot, otherwise the
     * Elementor default. Replacement tools use this so an entry that omits a
     * title keeps the user's name instead of silently reverting it.
     *
     * @param string $key 'system_colors' or 'system_typography'.
     * @return array<string,string>
     * @api pro
     */
    public static function system_slot_titles(int $kit_id, string $key): array
    {
        $defaults = 'system_colors' === $key ? self::DEFAULT_SYSTEM_COLORS : self::DEFAULT_SYSTEM_TYPOGRAPHY;
        $titles   = array_column($defaults, 'title', '_id');

        foreach (self::view($kit_id)[$key] as $entry) {
            if (is_array($entry) && isset($entry['_id'], $entry['title']) && '' !== (string) $entry['title']) {
                $titles[(string) $entry['_id']] = (string) $entry['title'];
            }
        }

        return $titles;
    }

    /**
     * A keyed subset of the persisted settings (absent keys are simply
     * omitted; the builder falls back to Elementor's own defaults for those).
     *
     * TODO(#60): extend SPACING_KEYS with the breakpoint-specific variants
     * (space_between_widgets_tablet etc.) once update-global-spacing lands;
     * reads should stay in lockstep with whatever that write tool can touch.
     */
    private static function subset(array $settings, array $keys): array
    {
        $subset = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $settings)) {
                $subset[$key] = $settings[$key];
            }
        }

        return $subset;
    }

    /** @api pro */
    public static function default_system_colors(): array
    {
        return self::DEFAULT_SYSTEM_COLORS;
    }

    /** @api pro */
    public static function default_system_typography(): array
    {
        return self::DEFAULT_SYSTEM_TYPOGRAPHY;
    }

    /**
     * Snapshot-first write of a top-level settings patch (e.g. new
     * system_colors / custom_colors arrays) into the kit's
     * `_elementor_page_settings`, merged over what is already stored.
     *
     * @return array|\WP_Error operation result or a mutation_failed error.
     * @api pro
     */
    public static function write(int $kit_id, array $patch, string $tool_name, array $args)
    {
        $merged = array_merge(self::settings($kit_id), $patch);
        // The kit's tokens are printed raw into every page's CSS; a user
        // without unfiltered_html keeps to values that stay inside their
        // rule (wpmcp-pro#994).
        $refusal = (new Kses_Safety())->values_refusal(self::settings($kit_id), $merged, 'Elementor kit', new Elementor_Settings_Code_Fields());
        if (null !== $refusal) {
            return $refusal;
        }
        $operation_id = wp_generate_uuid4();

        try {
            Safe_Mutation::run(
                [
                    'operation_id' => $operation_id,
                    'object_type'  => 'post',
                    'object_id'    => $kit_id,
                    'session_id'   => (string) ($args['session_id'] ?? 'default'),
                    'tool_name'    => $tool_name,
                    'args'         => $args,
                ],
                function () use ($kit_id, $merged) {
                    // update_post_meta() unslashes; slash so CSS and JSON escapes survive.
                    update_post_meta($kit_id, '_elementor_page_settings', wp_slash($merged));
                    Elementor_Cache::clear_all();
                    return true;
                },
                function () use ($kit_id, $patch) {
                    clean_post_cache($kit_id);
                    $saved = self::settings($kit_id);
                    foreach ($patch as $key => $value) {
                        if (! array_key_exists($key, $saved) || $saved[$key] != $value) { // phpcs:ignore
                            return false;
                        }
                    }
                    return true;
                }
            );
        } catch (Mutation_Failed $e) {
            return new \WP_Error(
                'mutation_failed',
                'The write did not store the intended kit settings; the kit was rolled back to its pre-operation state.'
            );
        } catch (\Throwable $e) {
            Rollback_Service::restore_operation($operation_id);
            return new \WP_Error(
                'mutation_failed',
                'The write failed mid-save and the kit was rolled back: ' . $e->getMessage()
            );
        }

        return [
            'operation_id'  => $operation_id,
            'kit_id'        => $kit_id,
            'settings_hash' => self::settings_hash($kit_id),
        ];
    }

    /**
     * Fill any missing system token (matched by _id) from the default set,
     * preserving the order and values of what the kit already stores.
     */
    private static function with_system_defaults(array $stored, array $defaults): array
    {
        $stored  = is_array($stored) ? array_values($stored) : [];
        $present = array_column($stored, '_id');

        foreach ($defaults as $default) {
            if (! in_array($default['_id'], $present, true)) {
                $stored[] = $default;
            }
        }

        return $stored;
    }
}
