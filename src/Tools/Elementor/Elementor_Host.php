<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The small adapter the widget schema service reaches Elementor through
 * (wpmcp-pro#22): Elementor's classes are not part of this plugin, so the
 * service holds them as plain objects and calls them here, by name, only
 * when the method exists.
 */
final class Elementor_Host
{
    /** Elementor's plugin instance, or null when Elementor is not loaded. */
    public function plugin(): ?object
    {
        $class = '\\Elementor\\Plugin';
        if (! class_exists($class) || ! is_callable([ $class, 'instance' ])) {
            return null;
        }
        $plugin = call_user_func([ $class, 'instance' ]);

        return is_object($plugin) ? $plugin : null;
    }

    /** One of Elementor's public managers (widgets_manager, controls_manager, breakpoints), or null. */
    public function service(string $name): ?object
    {
        $plugin  = $this->plugin();
        $service = null === $plugin ? null : ( get_object_vars($plugin)[ $name ] ?? null );

        return is_object($service) ? $service : null;
    }

    /**
     * $object->$method(...$args), or null when the object has no such method
     * or it throws.
     */
    public function call(?object $object, string $method, mixed ...$args): mixed
    {
        if (null === $object || ! method_exists($object, $method)) {
            return null;
        }
        $callable = [ $object, $method ];
        if (! is_callable($callable)) {
            return null;
        }
        try {
            return call_user_func_array($callable, $args);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** A widget registered under this name that is a real widget, not one of free Elementor's Pro promotion placeholders. */
    public function installed_widget(string $name): ?object
    {
        $widget = $this->call($this->service('widgets_manager'), 'get_widget_types', $name);
        if (! is_object($widget) || 0 === strpos(get_class($widget), 'Elementor\\Modules\\Promotions\\')) {
            return null;
        }

        return $widget;
    }

    public function text(?object $object, string $method): string
    {
        $value = $this->call($object, $method);

        return is_scalar($value) ? (string) $value : '';
    }
}
