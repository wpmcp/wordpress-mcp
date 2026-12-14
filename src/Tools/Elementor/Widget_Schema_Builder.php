<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads one registered Elementor widget's control stack as the editor sees
 * it and turns it into the normalized schema the widget schema service
 * caches (wpmcp-pro#22).
 *
 * Elementor builds a lighter stack outside the editor and REST requests
 * (Performance::should_optimize_controls): it drops labels, options, units
 * and ranges, and moves every style control out of get_controls(). An MCP
 * request over HTTP is a REST request and gets the full stack, but a
 * WP-CLI run or a test does not, so the stack is rebuilt here with the
 * optimization off, then dropped again so the rest of the request rebuilds
 * it the way Elementor would have.
 *
 * The normalized schema keeps every control that holds a setting (layout
 * controls such as sections, headings and dividers are left out), keyed by
 * setting key, with: type, label, tab, section, default, options (value =>
 * label), multiple, condition(s), dynamic support, responsive (true, or the
 * devices it is limited to), units, ranges, number bounds, a switcher's
 * return value, a repeater's fields (normalized the same way) and, for the
 * fields of a group control, the group type and instance name. Responsive
 * copies Elementor adds per device (`gap_tablet`) fold into their base
 * control, which is marked responsive.
 * @api pro
 */
final class Widget_Schema_Builder
{
    /**
     * Control types that only lay out the editor panel and hold no setting.
     *
     * @api pro
     */
    public const LAYOUT_TYPES = [ 'section', 'tabs', 'tab', 'heading', 'raw_html', 'divider', 'alert', 'notice', 'deprecated_notice', 'button' ];

    /**
     * Control types whose options are the values the setting accepts.
     *
     * @api pro
     */
    public const CHOICE_TYPES = [ 'select', 'select2', 'choose', 'visual_choice' ];

    /** How Elementor's Group_Control_Base marks every field it adds: group type, then field id. */
    private const GROUP_CLASSES = '/(?:^|\s)elementor-group-control-(\S+) elementor-group-control elementor-group-control-(\S+)(?:\s|$)/';

    /** Elementor's class that decides whether a request gets the lighter stack. */
    private const PERFORMANCE_CLASS = 'Elementor\\Core\\Frontend\\Performance';

    /**
     * Device names Elementor can have, whether active or not.
     *
     * @api pro
     */
    public const ALL_DEVICES = [ 'widescreen', 'laptop', 'tablet_extra', 'tablet', 'mobile_extra', 'mobile' ];

    /** @api pro */
    public function __construct(private readonly Elementor_Host $host = new Elementor_Host())
    {
    }

    /**
     * The widget's controls as the editor builds them.
     *
     * @return array<string, mixed>
     * @api pro
     */
    public function editor_controls(object $widget): array
    {
        $controls = $this->host->service('controls_manager');
        if (null === $controls || ! method_exists($controls, 'delete_stack')) {
            return $this->keyed($this->host->call($widget, 'get_controls'));
        }
        $stacks   = $this->stacks_of($widget);
        $mode     = $this->performance_switch();
        $previous = null === $mode ? null : $mode->getValue();
        if (null !== $mode) {
            $mode->setValue(null, false);
        }

        try {
            foreach ($stacks as $stack) {
                $this->host->call($controls, 'delete_stack', $stack);
            }
            $read = $this->host->call($widget, 'get_controls');
        } finally {
            foreach ($stacks as $stack) {
                $this->host->call($controls, 'delete_stack', $stack);
            }
            if (null !== $mode) {
                $mode->setValue(null, $previous);
            }
        }

        return $this->keyed($read);
    }

    /**
     * @return array<string, mixed>
     */
    private function keyed(mixed $read): array
    {
        $out = [];
        foreach (is_array($read) ? $read : [] as $name => $control) {
            $out[ (string) $name ] = $control;
        }

        return $out;
    }

    /**
     * The widget's own stack and the common (Advanced tab) widget stacks it
     * merges in, which must all be rebuilt for a full read.
     *
     * @return list<object>
     */
    private function stacks_of(object $widget): array
    {
        $manager = $this->host->service('widgets_manager');
        $stacks  = [ $widget ];
        foreach ([ 'common', 'common-optimized' ] as $name) {
            $common = $this->host->call($manager, 'get_widget_types', $name);
            if (is_object($common) && $common !== $widget) {
                $stacks[] = $common;
            }
        }

        return $stacks;
    }

    /** Elementor's private "this is a front-end request" flag, or null when this Elementor has none. */
    private function performance_switch(string $class = self::PERFORMANCE_CLASS): ?\ReflectionProperty
    {
        if (! class_exists($class) || ! property_exists($class, 'is_frontend')) {
            return null;
        }
        try {
            $property = ( new \ReflectionClass($class) )->getProperty('is_frontend');
        } catch (\ReflectionException $e) {
            return null;
        }

        return $property->isStatic() ? $property : null;
    }

    /**
     * Normalize a control stack (see the class docblock).
     *
     * @param array<array-key, mixed> $controls name => Elementor control definition
     * @return array{controls: array<string, array<string, mixed>>, sections: array<string, array<string, string>>}
     * @api pro
     */
    public static function normalize(array $controls): array
    {
        $rows     = [];
        $sections = [];
        $copies   = [];

        foreach ($controls as $name => $control) {
            if (! is_array($control)) {
                continue;
            }
            $name = (string) $name;
            $type = is_string($control['type'] ?? null) ? $control['type'] : 'text';

            if ('section' === $type) {
                $sections[ $name ] = self::section_row($control);
                continue;
            }
            if (in_array($type, self::LAYOUT_TYPES, true)) {
                continue;
            }

            $device = self::copy_device($name, $control);
            if (null !== $device) {
                $copies[ substr($name, 0, -strlen($device) - 1) ][] = $device;
                continue;
            }

            $rows[ $name ] = self::row($name, $type, $control);
        }

        foreach (array_keys($copies) as $base) {
            if (isset($rows[ $base ]) && ! isset($rows[ $base ]['responsive'])) {
                $rows[ $base ]['responsive'] = true;
            }
        }

        return [ 'controls' => self::popover_toggles($rows), 'sections' => $sections ];
    }

    /**
     * A group control's popover toggle (`title_typography_typography`) does
     * not carry the group classes its fields do; it belongs to the group
     * whose instance name prefixes it.
     *
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function popover_toggles(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if (is_string($row['group_name'] ?? null) && is_string($row['group'] ?? null)) {
                $groups[ $row['group_name'] ] = $row['group'];
            }
        }
        foreach ($rows as $name => $row) {
            if ('popover_toggle' !== ( $row['type'] ?? '' ) || isset($row['group'])) {
                continue;
            }
            foreach ($groups as $instance => $group) {
                $prefix = $instance . '_';
                if (0 === strpos($name, $prefix) && strlen($name) > strlen($prefix)) {
                    $rows[ $name ]['group']       = $group;
                    $rows[ $name ]['group_name']  = $instance;
                    $rows[ $name ]['group_field'] = substr($name, strlen($prefix));
                    break;
                }
            }
        }

        return $rows;
    }

    /**
     * The device a responsive copy was made for (`gap_tablet` for tablet),
     * or null when the control is not such a copy.
     *
     * @param array<mixed> $control
     */
    private static function copy_device(string $name, array $control): ?string
    {
        $responsive = $control['responsive'] ?? null;
        if (! is_array($responsive) || ! self::truthy($control['parent'] ?? null)) {
            return null;
        }
        $device = $responsive['max'] ?? $responsive['min'] ?? null;
        if (! is_string($device) || 'desktop' === $device) {
            return null;
        }
        $suffix = '_' . $device;

        return strlen($name) > strlen($suffix) && substr($name, -strlen($suffix)) === $suffix ? $device : null;
    }

    /**
     * @param array<mixed> $control
     * @return array<string, string>
     */
    private static function section_row(array $control): array
    {
        $row   = [];
        $label = self::text($control['label'] ?? null);
        if ('' !== $label) {
            $row['label'] = $label;
        }
        $row['tab'] = is_string($control['tab'] ?? null) && '' !== $control['tab'] ? $control['tab'] : 'content';

        return $row;
    }

    /**
     * @param array<mixed> $control
     * @return array<string, mixed>
     */
    private static function row(string $name, string $type, array $control): array
    {
        $row   = [ 'type' => $type ];
        $label = self::text($control['label'] ?? null);
        if ('' !== $label) {
            $row['label'] = $label;
        }
        $row['tab'] = is_string($control['tab'] ?? null) && '' !== $control['tab'] ? $control['tab'] : 'content';
        if (is_string($control['section'] ?? null) && '' !== $control['section']) {
            $row['section'] = $control['section'];
        }

        $default = $control['default'] ?? ( $control['desktop_default'] ?? null );
        if (null !== $default && '' !== $default && [] !== $default && ! is_object($default)) {
            $row['default'] = self::plain($default);
        }

        $options = self::options($control);
        if ([] !== $options) {
            $row['options'] = $options;
        }
        if (self::truthy($control['multiple'] ?? null)) {
            $row['multiple'] = true;
        }

        foreach ([ 'condition', 'conditions' ] as $key) {
            if (is_array($control[ $key ] ?? null) && [] !== $control[ $key ]) {
                $row[ $key ] = self::plain($control[ $key ]);
            }
        }

        if (is_array($control['dynamic'] ?? null) && self::truthy($control['dynamic']['active'] ?? null)) {
            $row['dynamic'] = true;
        }

        $responsive = self::responsive($control);
        if (null !== $responsive) {
            $row['responsive'] = $responsive;
        }

        if (is_array($control['size_units'] ?? null) && [] !== $control['size_units']) {
            $row['units'] = array_values(array_map('strval', array_filter($control['size_units'], 'is_scalar')));
        }
        if (is_array($control['range'] ?? null) && [] !== $control['range']) {
            $row['range'] = self::plain($control['range']);
        }
        foreach ([ 'min', 'max', 'step' ] as $key) {
            if (isset($control[ $key ]) && is_numeric($control[ $key ])) {
                $row[ $key ] = $control[ $key ] + 0;
            }
        }

        if ('switcher' === $type) {
            $row['return_value'] = is_scalar($control['return_value'] ?? null) ? (string) $control['return_value'] : 'yes';
        }

        // Repeater subclasses (Elementor Pro's form-fields-repeater, addon
        // repeaters) carry fields too and get them normalized the same way.
        if (is_array($control['fields'] ?? null) && [] !== $control['fields']) {
            $fields = [];
            foreach ($control['fields'] as $key => $field) {
                if (is_array($field)) {
                    $fields[ is_string($field['name'] ?? null) ? $field['name'] : (string) $key ] = $field;
                }
            }
            $row['fields'] = self::normalize($fields)['controls'];
            foreach ($row['fields'] as $field_name => $field_row) {
                unset($row['fields'][ $field_name ]['tab'], $row['fields'][ $field_name ]['section']);
            }
            unset($row['fields']['_id']);
        }

        $classes = is_string($control['classes'] ?? null) ? $control['classes'] : '';
        if (1 === preg_match(self::GROUP_CLASSES, $classes, $match)) {
            $suffix = '_' . $match[2];
            if (strlen($name) > strlen($suffix) && substr($name, -strlen($suffix)) === $suffix) {
                $row['group']       = $match[1];
                $row['group_name']  = substr($name, 0, -strlen($suffix));
                $row['group_field'] = $match[2];
            }
        }

        return $row;
    }

    /**
     * True for a control Elementor keeps one value per device for, or the
     * list of devices it is limited to; null when it is not responsive.
     *
     * @param array<mixed> $control
     * @return true|list<string>|null
     */
    private static function responsive(array $control): bool|array|null
    {
        $responsive = $control['responsive'] ?? null;
        $single     = self::truthy($control['is_responsive'] ?? null);
        $base_copy  = is_array($responsive) && ! self::truthy($control['parent'] ?? null) && 'desktop' === ( $responsive['max'] ?? $responsive['min'] ?? null );
        if (! $single && ! $base_copy) {
            return null;
        }
        if (is_array($responsive) && is_array($responsive['devices'] ?? null)) {
            $devices = array_values(array_filter(
                array_map('strval', array_filter($responsive['devices'], 'is_scalar')),
                static fn (string $device): bool => 'desktop' !== $device
            ));
            return $devices;
        }

        return true;
    }

    /**
     * A select-like control's options as value => label.
     *
     * @param array<mixed> $control
     * @return array<string, string>
     */
    private static function options(array $control): array
    {
        $type = is_string($control['type'] ?? null) ? $control['type'] : '';
        if (! in_array($type, self::CHOICE_TYPES, true)) {
            return [];
        }
        $options = is_array($control['options'] ?? null) ? $control['options'] : [];
        if ([] === $options && is_array($control['groups'] ?? null)) {
            foreach ($control['groups'] as $group) {
                if (is_array($group) && is_array($group['options'] ?? null)) {
                    $options += $group['options'];
                }
            }
        }

        $out = [];
        foreach ($options as $value => $label) {
            if (is_array($label)) {
                $label = $label['title'] ?? ( $label['label'] ?? '' );
            }
            $out[ (string) $value ] = self::text($label);
        }

        return $out;
    }

    /** PHP's truthiness, spelled out (empty() is not allowed here). */
    private static function truthy(mixed $value): bool
    {
        return ! in_array($value, [ null, false, '', 0, '0', [] ], true);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim(wp_strip_all_tags((string) $value)) : '';
    }

    /**
     * $value with anything that is not plain data (such as a callback) dropped.
     */
    private static function plain(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                if (! is_object($item)) {
                    $out[ $key ] = self::plain($item);
                }
            }
            return $out;
        }

        return is_object($value) ? null : $value;
    }
}
