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
 * stack by Widget_Schema_Builder and cached by Widget_Schema_Cache under a
 * key of everything that can change a widget's controls (env_key).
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
    /** Bump when the normalized shape changes, so old cache entries miss. */
    public const FORMAT = 1;

    /** @var array<string, array<string, mixed>> per-instance memo, keyed by widget */
    private array $memo = [];

    private ?string $env_key = null;

    public function __construct(
        private readonly Elementor_Host $host = new Elementor_Host(),
        private readonly Widget_Schema_Builder $builder = new Widget_Schema_Builder(),
        private readonly Widget_Schema_Cache $cache = new Widget_Schema_Cache()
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

        if (isset($this->memo[ $widget_name ])) {
            return $this->memo[ $widget_name ];
        }

        $key    = $this->env_key();
        $schema = $this->cache->get($widget_name, $key);
        if (null === $schema) {
            $schema = $this->build($widget);
            $this->cache->put($widget_name, $key, $schema);
        }

        return $this->memo[ $widget_name ] = $schema;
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
     * The key every cached schema is built under: anything that can change a
     * widget's controls is in it.
     */
    public function env_key(): string
    {
        if (null !== $this->env_key) {
            return $this->env_key;
        }
        [ $active ] = $this->devices();
        $theme = wp_get_theme();

        return $this->env_key = md5((string) wp_json_encode([
            self::FORMAT,
            $this->constant('ELEMENTOR_VERSION'),
            $this->constant('ELEMENTOR_PRO_VERSION'),
            $this->plugin_versions(),
            $theme->get_stylesheet() . '@' . (string) $theme->get('Version'),
            $active,
            get_locale(),
            $this->cache->generation(),
        ]));
    }

    private function constant(string $name): string
    {
        $value = defined($name) ? constant($name) : '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Active plugin files with their versions, network-active ones included.
     *
     * @return array<string, string>
     */
    private function plugin_versions(): array
    {
        $files = get_option('active_plugins', []);
        $files = is_array($files) ? array_values(array_filter($files, 'is_string')) : [];
        if (is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', []);
            if (is_array($network)) {
                $files = array_merge($files, array_map('strval', array_keys($network)));
            }
        }
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $all = get_plugins();

        $versions = [];
        foreach (array_unique($files) as $file) {
            $data              = $all[ $file ] ?? [];
            $versions[ $file ] = is_scalar($data['Version'] ?? null) ? (string) $data['Version'] : '';
        }
        ksort($versions);

        return $versions;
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
