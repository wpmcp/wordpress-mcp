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
 * cannot show. Rendered elements are also checked for faults a data read
 * misses: a widget with no text or media, an image with an empty src or a
 * deleted attachment (wpmcp-pro#794); and, from settings, a px width wider
 * than the tablet or mobile viewport (wpmcp-pro#795).
 *
 * Sits in src/Tools/Context beside Elementor_Token_Scan for the same reason:
 * the WooCommerce flavor prunes src/Tools/Elementor.
 */
final class Elementor_Render_Map
{
    /** At most this many elements are listed. */
    public const LIMIT = 300;

    /** Viewport widths the fixed-width check uses (wpmcp-pro#795). */
    private const VIEWPORTS = ['tablet' => 768, 'mobile' => 360];

    /** Viewports for the client-side screenshot recipe (wpmcp-pro#796). */
    public const SHOT_VIEWPORTS = [360, 768, 1440];

    /** Widgets that render no text or media by design. */
    private const EMPTY_BY_DESIGN = ['spacer', 'divider', 'menu-anchor'];

    /**
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, empty:list<string>, broken_images:list<array{id:string, src:string}>, fixed_widths:list<array<string, int|string>>, truncated:bool}|null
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
     * @param list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, settings?:array<array-key, mixed>, parent_type?:string}> $elements
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, empty:list<string>, broken_images:list<array{id:string, src:string}>, fixed_widths:list<array<string, int|string>>, truncated:bool}
     */
    public static function build(array $elements, string $html): array
    {
        $rendered = array_flip(self::rendered_ids($html));
        $nodes    = self::nodes_by_id($html);

        $out     = [];
        $missing = [];
        $empty   = [];
        $broken  = [];
        $wide    = [];
        foreach (array_slice($elements, 0, self::LIMIT) as $element) {
            $settings = $element['settings'] ?? [];
            $parent   = $element['parent_type'] ?? '';
            unset($element['settings'], $element['parent_type']);
            $id      = $element['id'];
            $present = isset($rendered[ $id ]);
            $out[]   = $element + ['present' => $present];
            if (! $present) {
                $missing[] = $id;
            }

            $node = $nodes[ $id ] ?? null;
            $srcs = null !== $node ? self::img_srcs($node) : [];
            if (null !== $node && 'widget' === $element['el_type'] && self::renders_nothing($node, $element['widget_type'])) {
                $empty[] = $id;
            }
            $bad = self::missing_attachment_url($settings);
            if (null === $bad) {
                $bad = in_array('', $srcs, true) ? '' : null;
            }
            if (null !== $bad) {
                $broken[] = ['id' => $id, 'src' => $bad];
            }
            $over = self::wider_than_viewport($element['el_type'], $parent, $settings);
            if ([] !== $over) {
                $wide[] = ['id' => $id] + $over;
            }
        }

        return ['elements' => $out, 'missing' => $missing, 'empty' => $empty, 'broken_images' => $broken, 'fixed_widths' => $wide, 'truncated' => count($elements) > self::LIMIT];
    }

    /**
     * wpmcp-pro#795: the px width an element is fixed at on each device where
     * it is wider than the viewport, with no override bringing it under.
     * A widget's custom width (_element_width "initial") carries down from
     * desktop to tablet to mobile. A full-width container's width carries
     * down to tablet only: Elementor does not inherit it on mobile, and a
     * boxed container ignores it. Widths Elementor caps are skipped (found
     * by the wpmcp-pro#797 browser run): a widget inside a container gets
     * max-width 100%, and a nested container (min-width 0) shrinks as a flex
     * item, so neither overflows; a widget in a legacy column and a top-level
     * container do.
     *
     * @param array<array-key, mixed> $settings
     * @return array<string, int>
     */
    private static function wider_than_viewport(string $el_type, string $parent_type, array $settings): array
    {
        if ('container' === $parent_type) {
            return [];
        }
        if ('container' === $el_type) {
            if ('full' !== ($settings['content_width'] ?? '')) {
                return [];
            }
            $chain = ['tablet' => ['width_tablet', 'width'], 'mobile' => ['width_mobile']];
        } elseif ('widget' === $el_type) {
            $chain = [
                'tablet' => ['_element_custom_width_tablet', '_element_custom_width'],
                'mobile' => ['_element_custom_width_mobile', '_element_custom_width_tablet', '_element_custom_width'],
            ];
        } else {
            return [];
        }

        $out = [];
        foreach (self::VIEWPORTS as $device => $viewport) {
            if ('widget' === $el_type && 'initial' !== self::first_set($settings, ['_element_width_' . $device, '_element_width_tablet', '_element_width'])) {
                continue;
            }
            $value = self::first_set($settings, $chain[ $device ]);
            if (is_array($value) && 'px' === ($value['unit'] ?? '') && is_numeric($value['size'] ?? null) && (float) $value['size'] > $viewport) {
                $out[ $device ] = (int) $value['size'];
            }
        }
        return $out;
    }

    /**
     * The first of the keys whose value is set (a slider whose size is not
     * blank, or a non-empty string): Elementor's responsive inheritance.
     *
     * @param array<array-key, mixed> $settings
     * @param list<string>            $keys
     */
    private static function first_set(array $settings, array $keys): mixed
    {
        foreach ($keys as $key) {
            $value = $settings[ $key ] ?? null;
            if (is_array($value) ? '' !== ($value['size'] ?? '') : (is_string($value) && '' !== $value)) {
                return $value;
            }
        }
        return null;
    }

    /**
     * wpmcp-pro#794: a widget wrapper with no visible text and no media.
     */
    private static function renders_nothing(\DOMElement $node, string $widget_type): bool
    {
        if (in_array($widget_type, self::EMPTY_BY_DESIGN, true)) {
            return false;
        }
        if ('' !== trim(str_replace("\u{a0}", ' ', $node->textContent))) {
            return false;
        }
        foreach (['img', 'svg', 'video', 'audio', 'iframe', 'picture', 'canvas', 'object', 'embed', 'input', 'select', 'textarea', 'button'] as $tag) {
            if ($node->getElementsByTagName($tag)->length > 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * The src of each img in the wrapper; a lazy-load data-src stands in
     * for a missing src.
     *
     * @return list<string>
     */
    private static function img_srcs(\DOMElement $node): array
    {
        $out = [];
        foreach ($node->getElementsByTagName('img') as $img) {
            $src   = $img->hasAttribute('src') ? $img->getAttribute('src') : $img->getAttribute('data-src');
            $out[] = trim($src);
        }
        return $out;
    }

    /**
     * The url of the first media setting ({id, url}) whose attachment no
     * longer exists, or null.
     *
     * @param array<array-key, mixed> $settings
     */
    private static function missing_attachment_url(array $settings): ?string
    {
        foreach ($settings as $value) {
            if (! is_array($value) || ! array_key_exists('url', $value) || ! is_numeric($value['id'] ?? null)) {
                continue;
            }
            $attachment = (int) $value['id'];
            if ($attachment > 0 && 'attachment' !== get_post_type($attachment)) {
                return is_string($value['url']) ? $value['url'] : '';
            }
        }
        return null;
    }

    /**
     * The first element carrying each data-id, in one pass over the HTML.
     *
     * @return array<string, \DOMElement>
     */
    private static function nodes_by_id(string $html): array
    {
        if ('' === trim($html)) {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $dom      = new \DOMDocument();
        $loaded   = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return [];
        }

        $out   = [];
        $found = (new \DOMXPath($dom))->query('//*[@data-id]');
        foreach (false === $found ? [] : $found as $node) {
            if ($node instanceof \DOMElement && ! isset($out[ $node->getAttribute('data-id') ])) {
                $out[ $node->getAttribute('data-id') ] = $node;
            }
        }
        return $out;
    }

    /**
     * wpmcp-pro#796: what the agent's own browser tool (Playwright, Chrome)
     * needs to capture the page and attribute a defect to an element: the
     * URL, the viewports, and a CSS selector per element id.
     *
     * @param list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}> $elements
     * @return array{url:string, viewports:list<int>, selectors:array<string, string>}
     */
    public static function recipe(string $url, array $elements): array
    {
        $selectors = [];
        foreach ($elements as $element) {
            $selectors[ $element['id'] ] = '[data-id="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $element['id']) . '"]';
        }
        return ['url' => $url, 'viewports' => self::SHOT_VIEWPORTS, 'selectors' => $selectors];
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
     * @return list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, settings:array<array-key, mixed>, parent_type:string}>
     */
    private static function flatten(array $tree, string $parent_type = ''): array
    {
        $out = [];
        foreach ($tree as $node) {
            if (! is_array($node)) {
                continue;
            }
            $id      = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
            $el_type = is_scalar($node['elType'] ?? null) ? (string) $node['elType'] : '';
            if ('' !== $id) {
                $settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];
                $out[]    = [
                    'id'          => $id,
                    'el_type'     => $el_type,
                    'widget_type' => is_scalar($node['widgetType'] ?? null) ? (string) $node['widgetType'] : '',
                    'hidden_on'   => self::hidden_on($settings),
                    'settings'    => $settings,
                    'parent_type' => $parent_type,
                ];
            }
            if (is_array($node['elements'] ?? null)) {
                $out = array_merge($out, self::flatten($node['elements'], $el_type));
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
