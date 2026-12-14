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
 * is hard-coded when it holds a literal colour (hex, rgb()/hsl() or a CSS
 * named colour, so a select such as `custom` is not one) and `__globals__`
 * has no binding for the same key. A font is `<group>_font_family` with a value and no
 * `__globals__` binding for the group (`<group>_typography`), which is where
 * Elementor records a global typography choice.
 *
 * Sits in src/Tools/Context beside Elementor_Snapshot_Walk for the same
 * reason: the WooCommerce flavor prunes src/Tools/Elementor.
 */
final class Elementor_Token_Scan
{
    /**
     * The CSS named colours (CSS Color Module Level 4). transparent and
     * currentcolor are left out: neither is a brand colour a kit global
     * would replace.
     */
    private const NAMED_COLOURS = [
        'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black',
        'blanchedalmond', 'blue', 'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate',
        'coral', 'cornflowerblue', 'cornsilk', 'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod',
        'darkgray', 'darkgreen', 'darkgrey', 'darkkhaki', 'darkmagenta', 'darkolivegreen', 'darkorange',
        'darkorchid', 'darkred', 'darksalmon', 'darkseagreen', 'darkslateblue', 'darkslategray',
        'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey',
        'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite',
        'gold', 'goldenrod', 'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred',
        'indigo', 'ivory', 'khaki', 'lavender', 'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue',
        'lightcoral', 'lightcyan', 'lightgoldenrodyellow', 'lightgray', 'lightgreen', 'lightgrey',
        'lightpink', 'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray', 'lightslategrey',
        'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen', 'magenta', 'maroon',
        'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple', 'mediumseagreen',
        'mediumslateblue', 'mediumspringgreen', 'mediumturquoise', 'mediumvioletred', 'midnightblue',
        'mintcream', 'mistyrose', 'moccasin', 'navajowhite', 'navy', 'oldlace', 'olive', 'olivedrab',
        'orange', 'orangered', 'orchid', 'palegoldenrod', 'palegreen', 'paleturquoise', 'palevioletred',
        'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue', 'purple', 'rebeccapurple', 'red',
        'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell', 'sienna',
        'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen', 'steelblue',
        'tan', 'teal', 'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke', 'yellow',
        'yellowgreen',
    ];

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
                // A *_color key can be a select (social-icons icon_color:
                // default or custom): only a literal colour is reported
                // (wpmcp-pro#762).
                if ($binding === $key && ! self::is_colour($value)) {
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

    /** Whether a value is a literal CSS colour: hex, rgb()/rgba()/hsl()/hsla(), or a named colour. */
    private static function is_colour(string $value): bool
    {
        $value = strtolower(trim($value));
        if (1 === preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{4}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value)) {
            return true;
        }
        if (1 === preg_match('/^(?:rgba?|hsla?)\(\s*[0-9.%+\-]+(?:\s*[,\s]\s*[0-9.%+\-a-z]+){2,3}\s*(?:\/\s*[0-9.%]+\s*)?\)$/', $value)) {
            return true;
        }
        return in_array($value, self::NAMED_COLOURS, true);
    }

    /** @param array<array-key,mixed> $globals */
    private static function bound(array $globals, string $key): bool
    {
        return isset($globals[ $key ]) && is_string($globals[ $key ]) && '' !== $globals[ $key ];
    }
}
