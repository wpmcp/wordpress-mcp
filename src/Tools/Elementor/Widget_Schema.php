<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The universal widget schema service (wpmcp-pro#22): the normalized control
 * schema of ANY widget registered with Elementor in this request (core,
 * Elementor Pro, third-party addons), read live from the widget's controls
 * stack by Widget_Schema_Builder.
 *
 * get() answers null for a name that is not a real installed widget: not
 * registered, or one of free Elementor's Pro promotion placeholders. Atomic
 * (Elementor 4 v4) widgets have props, not controls; their schema says
 * atomic and carries no controls.
 *
 * Schema shape: widget, title, source (the plugin or theme slug the widget
 * class lives in, when known), atomic, devices (active breakpoint devices
 * other than desktop), inactive_devices, controls and sections (see
 * Widget_Schema_Builder::normalize).
 */
final class Widget_Schema
{
    /** @var array<string, array<string, mixed>> per-instance memo, keyed by widget */
    private array $memo = [];

    public function __construct(
        private readonly Elementor_Host $host = new Elementor_Host(),
        private readonly Widget_Schema_Builder $builder = new Widget_Schema_Builder()
    ) {
    }

    /**
     * The schema of a real installed widget, or null.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $widget_name): ?array
    {
        $widget = $this->host->installed_widget($widget_name);
        if (null === $widget) {
            return null;
        }

        if (! isset($this->memo[ $widget_name ])) {
            $this->memo[ $widget_name ] = $this->build($widget);
        }

        return $this->memo[ $widget_name ];
    }

    /**
     * @return array<string, mixed>
     */
    private function build(object $widget): array
    {
        [ $active, $inactive ] = $this->devices();
        $schema = [
            'widget'           => $this->host->text($widget, 'get_name'),
            'title'            => $this->host->text($widget, 'get_title'),
            'source'           => $this->source($widget),
            'atomic'           => $this->is_atomic($widget),
            'devices'          => $active,
            'inactive_devices' => $inactive,
            'controls'         => [],
            'sections'         => [],
        ];
        if ($schema['atomic']) {
            return $schema;
        }

        $normalized = Widget_Schema_Builder::normalize($this->builder->editor_controls($widget));

        return array_merge($schema, $normalized);
    }

    /**
     * Active and inactive breakpoint devices other than desktop.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function devices(): array
    {
        $active      = [ 'tablet', 'mobile' ];
        $breakpoints = $this->host->call($this->host->service('breakpoints'), 'get_active_breakpoints');
        if (is_array($breakpoints)) {
            $active = array_map('strval', array_keys($breakpoints));
        }
        $active   = array_values(array_filter($active, static fn (string $device): bool => 'desktop' !== $device));
        $inactive = array_values(array_diff(Widget_Schema_Builder::ALL_DEVICES, $active));

        return [ $active, $inactive ];
    }

    /** The plugin or theme directory the widget class lives in, or '' when neither. */
    private function source(object $widget): string
    {
        $file = ( new \ReflectionClass($widget) )->getFileName();
        if (! is_string($file)) {
            return '';
        }
        $file = wp_normalize_path($file);
        foreach ([ WP_PLUGIN_DIR, get_theme_root() ] as $root) {
            $root = trailingslashit(wp_normalize_path($root));
            if (0 === strpos($file, $root)) {
                $rest = substr($file, strlen($root));
                $slug = strstr($rest, '/', true);
                return false === $slug ? '' : $slug;
            }
        }

        return '';
    }

    private function is_atomic(object $widget): bool
    {
        return method_exists($widget, 'get_props_schema') || is_a($widget, '\\Elementor\\Modules\\AtomicWidgets\\Elements\\Atomic_Widget_Base');
    }
}
