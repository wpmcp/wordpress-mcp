<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Finds Elementor settings that hard-code a colour or a font family instead
 * of binding a kit global (wpmcp-pro#455). Page scope here; a site-wide
 * audit can run it over every page's elements.
 *
 * A colour control is a setting key that is `color` or ends in `_color`; it
 * is hard-coded when it holds a value and `__globals__` has no binding for
 * the same key. A font is `<group>_font_family` with a value and no
 * `__globals__` binding for the group (`<group>_typography`), which is where
 * Elementor records a global typography choice.
 *
 * Sits in src/Tools/Context beside Elementor_Snapshot_Walk for the same
 * reason: the WooCommerce flavor prunes src/Tools/Elementor.
 */
final class Elementor_Token_Scan
{
    /**
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $elements
     * @return list<array{element_id:string, setting:string, value:string}>
     */
    public static function hard_coded(array $elements): array
    {
        $out = [];
        foreach ($elements as $element) {
            $settings = $element['settings'];
            $globals  = isset($settings['__globals__']) && is_array($settings['__globals__']) ? $settings['__globals__'] : [];
            foreach ($settings as $key => $value) {
                if (! is_string($key) || ! is_string($value) || '' === trim($value)) {
                    continue;
                }
                $binding = self::binding_key($key);
                if (null === $binding || self::bound($globals, $binding)) {
                    continue;
                }
                $out[] = ['element_id' => $element['id'], 'setting' => $key, 'value' => $value];
            }
        }
        return $out;
    }

    /** The `__globals__` key that would bind this setting, or null when it is not a colour or font setting. */
    private static function binding_key(string $key): ?string
    {
        if ('color' === $key || str_ends_with($key, '_color')) {
            return $key;
        }
        if (str_ends_with($key, '_font_family')) {
            return substr($key, 0, -strlen('_font_family')) . '_typography';
        }
        return null;
    }

    /** @param array<array-key,mixed> $globals */
    private static function bound(array $globals, string $key): bool
    {
        return isset($globals[ $key ]) && is_string($globals[ $key ]) && '' !== $globals[ $key ];
    }
}
