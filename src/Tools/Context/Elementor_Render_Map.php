<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The render map for get-rendered-html's render_map option (wpmcp-pro#27):
 * every element in a post's `_elementor_data` and whether the visitor-view
 * HTML carries it. Elementor prints each element's id as data-id on its
 * wrapper, so an element whose id is not in the render did not render
 * (removed, hidden by a condition, or broken), which a stored-data read
 * cannot show.
 *
 * Sits in src/Tools/Context beside Elementor_Token_Scan for the same reason:
 * the WooCommerce flavor prunes src/Tools/Elementor.
 */
final class Elementor_Render_Map
{
    /** At most this many elements are listed. */
    public const LIMIT = 300;

    /**
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, truncated:bool}|null
     *         null when the post has no Elementor data.
     */
    public static function for_post(int $post_id, string $html): ?array
    {
        $raw = get_post_meta($post_id, '_elementor_data', true);
        $tree = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($tree) || [] === $tree) {
            return null;
        }

        return self::build(self::flatten($tree), $html);
    }

    /**
     * @param list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>}> $elements
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, truncated:bool}
     */
    public static function build(array $elements, string $html): array
    {
        $rendered = array_flip(self::rendered_ids($html));

        $out     = [];
        $missing = [];
        foreach (array_slice($elements, 0, self::LIMIT) as $element) {
            $present = isset($rendered[ $element['id'] ]);
            $out[]   = $element + ['present' => $present];
            if (! $present) {
                $missing[] = $element['id'];
            }
        }

        return ['elements' => $out, 'missing' => $missing, 'truncated' => count($elements) > self::LIMIT];
    }

    /**
     * The data-id values in the HTML.
     *
     * @return list<string>
     */
    public static function rendered_ids(string $html): array
    {
        preg_match_all('/\sdata-id\s*=\s*["\']([A-Za-z0-9_-]+)["\']/', $html, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Depth-first list of the tree's elements.
     *
     * @param array<array-key, mixed> $tree
     * @return list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>}>
     */
    private static function flatten(array $tree): array
    {
        $out = [];
        foreach ($tree as $node) {
            if (! is_array($node)) {
                continue;
            }
            $id = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
            if ('' !== $id) {
                $out[] = [
                    'id'          => $id,
                    'el_type'     => is_scalar($node['elType'] ?? null) ? (string) $node['elType'] : '',
                    'widget_type' => is_scalar($node['widgetType'] ?? null) ? (string) $node['widgetType'] : '',
                    'hidden_on'   => self::hidden_on(is_array($node['settings'] ?? null) ? $node['settings'] : []),
                ];
            }
            if (is_array($node['elements'] ?? null)) {
                $out = array_merge($out, self::flatten($node['elements']));
            }
        }
        return $out;
    }

    /**
     * The devices an element is hidden on, from Elementor's hide_<device>
     * settings ("hidden-mobile" when set, "" when not), custom breakpoints
     * included, widest first (wpmcp-pro#793). Other hide_* keys, such as a
     * widget's own hide_title, are not device visibility and are ignored.
     *
     * @param array<array-key, mixed> $settings
     * @return list<string>
     */
    private static function hidden_on(array $settings): array
    {
        $out = [];
        foreach (['desktop', 'widescreen', 'laptop', 'tablet_extra', 'tablet', 'mobile_extra', 'mobile'] as $device) {
            $value = $settings[ 'hide_' . $device ] ?? '';
            if (is_string($value) && str_starts_with($value, 'hidden-')) {
                $out[] = $device;
            }
        }
        return $out;
    }
}
