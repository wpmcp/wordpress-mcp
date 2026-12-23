<?php

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only: return the settings schema for a single Elementor widget type.
 *
 * By default, cataloged widgets (Widget_Catalog, issue #59) answer with the
 * hand-curated subset - typed params, defaults, responsive hints, and the
 * plugin the widget needs - which is what an agent should reach for first.
 *
 * Every other installed widget (Elementor Pro, third-party addons) answers
 * from the universal widget schema service (Widget_Schema, wpmcp-pro#22),
 * and any widget does with an explicit `mode`:
 *
 * - mode "summary" (the default for non-cataloged widgets): the Content and
 *   Style controls with type, label, option keys or count and responsive
 *   flag, group controls folded, the Advanced tab as a count (see
 *   Widget_Schema_View::summary).
 * - mode "detailed": the full definitions (options, units, ranges,
 *   conditions, dynamic support, repeater fields, defaults) of the
 *   `controls` and/or `sections` named.
 *
 * Atomic (Elementor v4) e-* widgets answer with their typed props instead
 * (wpmcp-pro#480, see atomic()).
 *
 * `full: true` without a mode keeps the earlier flat list of every control
 * (type, label, default, section). Free Elementor's promotion placeholders
 * for Pro widgets are never answered as the widget: they report
 * widget_not_installed.
 *
 * Never mutates anything, so this is not routed through the safety core.
 * Needs the Elementor runtime: the ability declares it in requires, and
 * the Registrar refuses with elementor_not_active when it is not loaded.
 */
class Get_Widget_Schema
{
    public const MODES = [ 'summary', 'detailed' ];

    /** Plain forms Atomic_Props wraps, for the kinds whose nested shape $$type does not tell. */
    private const PLAIN_FORMS = [
        'attributes' => [ 'data-name' => 'value' ],
        'link'       => [ 'url' => 'https://example.com', 'target_blank' => false ],
        'image'      => [ 'id' => 123, 'alt' => 'Text' ],
        'size'       => [ 'size' => 24, 'unit' => 'px' ],
    ];

    public function handle(array $args)
    {
        if (empty($args['widget_name'])) {
            return new \WP_Error('missing_widget_name', 'A widget_name is required.');
        }

        $widget_name = (string) $args['widget_name'];
        $full        = ! empty($args['full']);
        $mode        = is_string($args['mode'] ?? null) ? $args['mode'] : '';
        $registered  = \Elementor\Plugin::instance()->widgets_manager->get_widget_types($widget_name);
        $cataloged   = Widget_Catalog::has($widget_name);

        if ('' !== $mode && ! in_array($mode, self::MODES, true)) {
            return new \WP_Error('invalid_mode', "Unknown mode '{$mode}'; use \"summary\" or \"detailed\".", [ 'status' => 400 ]);
        }

        if (null === $registered && ! $cataloged) {
            return new \WP_Error('unknown_widget', "No Elementor widget registered as '{$widget_name}'.");
        }

        if ('' === $mode && ! $full && $cataloged) {
            $schema = Widget_Catalog::curated_schema($widget_name);

            return [
                'widget_name' => $widget_name,
                'curated'     => true,
                'requires'    => $schema['requires'],
                'available'   => null !== Widget_Catalog::installed_widget($widget_name),
                'category'    => $schema['category'],
                'purpose'     => $schema['purpose'],
                'params'      => $schema['params'],
            ];
        }

        $installed = Widget_Catalog::installed_widget($widget_name);
        if (null === $installed) {
            $why = $cataloged ? 'is cataloged but not installed' : 'is only a placeholder for a widget that is not installed (Elementor Pro, most likely)';
            return new \WP_Error(
                'widget_not_installed',
                "Widget '{$widget_name}' {$why}, so its control stack cannot be introspected.",
                [ 'status' => 404, 'available' => false ]
            );
        }

        if ('' === $mode && $full) {
            return [
                'widget_name' => $widget_name,
                'curated'     => false,
                'controls'    => Widget_View::controls($installed),
            ];
        }

        $schema = ( new Widget_Schema() )->get($widget_name);
        if (null === $schema) {
            return new \WP_Error('widget_not_installed', "Widget '{$widget_name}' is not installed.", [ 'status' => 404 ]);
        }
        if (true === ($schema['atomic'] ?? false)) {
            return self::atomic($widget_name, $schema);
        }

        $head = [
            'widget_name' => $widget_name,
            'title'       => $schema['title'],
            'curated'     => false,
            'mode'        => '' === $mode ? 'summary' : $mode,
            'source'      => $schema['source'],
            'breakpoints' => $schema['devices'],
        ];
        if ($cataloged) {
            $head['cataloged'] = true;
        }
        if ('' === $head['source']) {
            unset($head['source']);
        }

        if ('detailed' === $mode) {
            $detail = Widget_Schema_View::detailed($schema, self::names($args['controls'] ?? null), self::names($args['sections'] ?? null));
            return is_wp_error($detail) ? $detail : $head + $detail;
        }

        return $head + Widget_Schema_View::summary($schema);
    }

    /**
     * An atomic (Elementor v4) widget has props, not controls (wpmcp-pro#480):
     * answer with each prop's `$$type`, enum, aliases and default, read from
     * Elementor's own props schema (Atomic_Prop_Schema), so an agent can build
     * add-atomic-widget settings without guessing. No metadata keeps the
     * earlier refusal; a schema that failed to read is reported as such.
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>|\WP_Error
     */
    private static function atomic(string $widget_name, array $schema): array|\WP_Error
    {
        $props   = Atomic_Prop_Schema::for_type($widget_name);
        $failure = Atomic_Prop_Schema::failure($widget_name);
        if (null !== $failure) {
            return new \WP_Error('atomic_schema_unreadable', $failure, [ 'status' => 500 ]);
        }
        if ([] === $props) {
            return new \WP_Error(
                'atomic_widget',
                "Widget '{$widget_name}' is an atomic (Elementor v4) widget: it has props, not controls. Use add-atomic-widget and update-atomic-widget.",
                [ 'status' => 400 ]
            );
        }

        $rows = [];
        foreach ($props as $name => $meta) {
            $row = [ 'type' => $meta['kind'] ];
            if (null !== $meta['enum']) {
                $row['enum'] = $meta['enum'];
            }
            if ([] !== $meta['aliases']) {
                $row['aliases'] = $meta['aliases'];
            }
            if (null !== $meta['default']) {
                $row['default'] = $meta['default'];
            }
            if (isset(self::PLAIN_FORMS[ $meta['kind'] ])) {
                $row['plain'] = self::PLAIN_FORMS[ $meta['kind'] ];
            }
            $rows[ $name ] = $row;
        }

        $out = [
            'widget_name' => $widget_name,
            'title'       => $schema['title'],
            'curated'     => false,
            'atomic'      => true,
            'source'      => $schema['source'],
            'props'       => $rows,
            'hint'        => 'Write with add-atomic-widget or update-atomic-widget; each prop value is {"$$type": <type>, "value": ...}, as in default, or the plain form where one is shown.',
        ];
        if ('' === $out['source']) {
            unset($out['source']);
        }

        return $out;
    }

    /**
     * A list of non-empty names from a string or an array of strings.
     *
     * @return list<string>
     */
    private static function names(mixed $value): array
    {
        if (is_string($value)) {
            $value = [ $value ];
        }
        if (! is_array($value)) {
            return [];
        }

        $names = array_map('strval', array_filter($value, 'is_scalar'));

        return array_values(array_unique(array_filter($names, static fn (string $name): bool => '' !== $name)));
    }
}
