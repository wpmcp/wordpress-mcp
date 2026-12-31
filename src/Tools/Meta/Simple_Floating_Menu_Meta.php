<?php

declare(strict_types=1);

namespace WPMCP\Tools\Meta;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Runs Simple Floating Menu's own cleaning over a menu's buttons and
 * settings before set-post-meta stores them (wpmcp-pro#1174). The plugin
 * cleans what its builder posts and trusts what it reads back, so a raw
 * write would skip its checks on links, icons, colors and sizes.
 */
final class Simple_Floating_Menu_Meta
{
    private const POST_TYPE = 'sffm-navigation';
    private const ITEMS     = '_sffm_items';
    private const CONFIG    = '_sffm_config';

    /** The plugin's own classes. */
    private const STORE  = 'SFM_Standalone_Store';
    private const PLUGIN = 'Simple_Floating_Menu';

    /** The value as the plugin would store it, or a WP_Error. */
    public static function clean(mixed $value, string $key, string $post_type): mixed
    {
        if (self::POST_TYPE !== $post_type || ! in_array($key, [ self::ITEMS, self::CONFIG ], true)) {
            return $value;
        }
        if (! is_array($value)) {
            return self::invalid('Simple Floating Menu stores an array here, so send the complete array.');
        }

        try {
            return self::ITEMS === $key ? self::items($value) : self::config($value);
        } catch (\BadMethodCallException) {
            return new \WP_Error('plugin_unavailable', 'Simple Floating Menu is not active, or this version stores menus differently, so its own checks cannot run. Nothing was written.', [ 'status' => 409 ]);
        } catch (\Throwable) {
            return self::invalid('Simple Floating Menu could not read this value. Read the field first and send it back in the same shape.');
        }
    }

    private static function invalid(string $message): \WP_Error
    {
        return new \WP_Error('invalid_value', $message . ' Nothing was written.', [ 'status' => 400 ]);
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>|\WP_Error
     */
    private static function items(array $value): array|\WP_Error
    {
        foreach ($value as $item) {
            $settings = is_array($item) ? ($item['settings'] ?? null) : null;
            if (! is_array($settings) || ! is_array($settings['floatingmenu'] ?? null)) {
                return self::invalid('Each button must keep the shape the field already uses, with its settings under settings.floatingmenu. Read the field first.');
            }
        }
        $buttons = self::call(self::STORE, 'to_flat_buttons', $value);
        $buttons = self::call(self::STORE, 'sanitize_buttons', $buttons);

        return self::call(self::STORE, 'to_stored_items', $buttons);
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>|\WP_Error
     */
    private static function config(array $value): array|\WP_Error
    {
        if (! is_array($value['floatmenu'] ?? null)) {
            return self::invalid('The menu settings must keep the shape the field already uses, under floatmenu. Read the field first.');
        }
        $defaults = self::call(self::PLUGIN, 'default_settings');
        $flat     = self::call(self::STORE, 'to_flat_config', $value);
        foreach ([ 'tooltip_font', 'button_shadow', 'tooltip_padding' ] as $group) {
            if (is_array($flat[ $group ] ?? null) && is_array($defaults[ $group ] ?? null)) {
                $flat[ $group ] = array_merge($defaults[ $group ], $flat[ $group ]);
            }
        }
        $settings            = array_merge($defaults, $flat);
        $settings['buttons'] = [];
        $instance            = is_callable([ self::PLUGIN, 'get_instance' ]) ? call_user_func([ self::PLUGIN, 'get_instance' ]) : null;
        $settings            = self::call($instance, 'sanitize_form', $settings);
        unset($settings['buttons']);
        // The plugin's own save sets the direction from the edge.
        $position = $settings['position'] ?? '';
        if (in_array($position, [ 'top-middle', 'bottom-middle' ], true)) {
            $settings['orientation'] = 'horizontal';
        } elseif (in_array($position, [ 'middle-left', 'middle-right' ], true)) {
            $settings['orientation'] = 'vertical';
        }

        return self::call(self::STORE, 'to_stored_config', $settings);
    }

    /**
     * A method of the plugin that answers with an array.
     *
     * @return array<mixed>
     * @throws \BadMethodCallException When this version has no such method.
     */
    private static function call(mixed $target, string $method, mixed ...$args): array
    {
        $callable = [ $target, $method ];
        $result   = is_callable($callable) ? call_user_func_array($callable, $args) : null;
        if (! is_array($result)) {
            throw new \BadMethodCallException('unavailable');
        }

        return $result;
    }
}
