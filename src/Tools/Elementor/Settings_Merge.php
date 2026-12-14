<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Merge a settings patch into an Elementor element's (or document's)
 * settings without losing what the patch does not name.
 *
 * - A null value removes the key (a responsive override, a binding).
 * - `__globals__` and `__dynamic__` are maps of bindings, one per setting,
 *   so they merge key by key: a patch that sets one binding keeps every
 *   other binding, and a null inside the map removes just that binding.
 *   A null for the whole map removes it.
 * - A map-valued control merges key by key only when its Elementor control
 *   type is one whose fields are independent (dimensions, gaps, slider,
 *   link, image dimensions, shadows), so `{"size": 3}` keeps the unit and
 *   `{"url": ...}` keeps a link's other fields. Every other value,
 *   including media (an old attachment id must never pair with a new url)
 *   and repeaters, is replaced as given, as is any value whose control type
 *   is unknown.
 * @api pro
 */
final class Settings_Merge
{
    /**
     * Settings that hold one binding per setting key.
     *
     * @api pro
     */
    public const BINDING_MAPS = ['__globals__', '__dynamic__'];

    /**
     * Elementor control types whose value fields can be patched one by one.
     *
     * @api pro
     */
    public const MERGEABLE_CONTROL_TYPES = [
        'dimensions',
        'gaps',
        'slider',
        'url',
        'image_dimensions',
        'box_shadow',
        'text_shadow',
    ];

    /**
     * @param array<string|int, mixed> $current
     * @param array<string|int, mixed> $patch
     * @param (callable(string): ?string)|null $control_type the control type of a setting key, or null when unknown
     * @return array<string|int, mixed>
     * @api pro
     */
    public static function apply(array $current, array $patch, ?callable $control_type = null): array
    {
        foreach ($patch as $key => $value) {
            if (null === $value) {
                unset($current[ $key ]);
                continue;
            }

            $existing = $current[ $key ] ?? null;

            if (in_array($key, self::BINDING_MAPS, true) && is_array($value)) {
                $map = self::merge_map(is_array($existing) ? $existing : [], $value);
                if ([] === $map) {
                    unset($current[ $key ]);
                } else {
                    $current[ $key ] = $map;
                }
                continue;
            }

            if (
                null !== $control_type
                && is_array($value)
                && is_array($existing)
                && self::is_map($value)
                && self::is_map($existing)
                && in_array($control_type((string) $key), self::MERGEABLE_CONTROL_TYPES, true)
            ) {
                $current[ $key ] = self::merge_map($existing, $value);
                continue;
            }

            $current[ $key ] = $value;
        }

        return $current;
    }

    /**
     * @param array<string|int, mixed> $current
     * @param array<string|int, mixed> $patch
     * @return array<string|int, mixed>
     */
    private static function merge_map(array $current, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if (null === $value) {
                unset($current[ $key ]);
            } else {
                $current[ $key ] = $value;
            }
        }

        return $current;
    }

    private static function is_map(mixed $value): bool
    {
        return is_array($value) && [] !== $value && ! array_is_list($value);
    }

    /**
     * Control types for an element's setting keys, read from Elementor's own
     * control stack for that element, or null for every key when Elementor
     * cannot instantiate it here.
     *
     * @param array<mixed> $element
     * @return callable(string): ?string
     * @api pro
     */
    public static function element_control_types(array $element): callable
    {
        $instance = null;
        $loaded   = false;

        return static function (string $key) use ($element, &$instance, &$loaded): ?string {
            if (! $loaded) {
                $loaded = true;
                $manager = self::elementor_service('elements_manager');
                if (is_object($manager) && method_exists($manager, 'create_element_instance')) {
                    try {
                        $created  = $manager->create_element_instance($element);
                        $instance = is_object($created) ? $created : null;
                    } catch (\Throwable $e) {
                        $instance = null;
                    }
                }
            }

            return self::type_of($instance, $key);
        };
    }

    /**
     * Control types for a document's page settings keys.
     *
     * @return callable(string): ?string
     * @api pro
     */
    public static function document_control_types(int $post_id): callable
    {
        $document = null;
        $loaded   = false;

        return static function (string $key) use ($post_id, &$document, &$loaded): ?string {
            if (! $loaded) {
                $loaded = true;
                $documents = self::elementor_service('documents');
                if (is_object($documents) && method_exists($documents, 'get')) {
                    try {
                        $found    = $documents->get($post_id, false);
                        $document = is_object($found) ? $found : null;
                    } catch (\Throwable $e) {
                        $document = null;
                    }
                }
            }

            return self::type_of($document, $key);
        };
    }

    /** One of Elementor's public managers (elements_manager, documents), or null when Elementor is not loaded. */
    private static function elementor_service(string $name): ?object
    {
        $plugin  = class_exists('\\Elementor\\Plugin') ? \Elementor\Plugin::instance() : null;
        $service = is_object($plugin) ? (get_object_vars($plugin)[ $name ] ?? null) : null;

        return is_object($service) ? $service : null;
    }

    /** $stack: an Elementor controls stack (element or document). */
    private static function type_of(?object $stack, string $key): ?string
    {
        if (null === $stack || ! method_exists($stack, 'get_controls')) {
            return null;
        }

        try {
            $control = $stack->get_controls($key);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($control) && is_string($control['type'] ?? null) ? $control['type'] : null;
    }
}
