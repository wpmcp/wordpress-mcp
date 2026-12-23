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
 * wrapper, and an atomic widget with no wrapper prints it as
 * data-interaction-id on its own tag (wordpress-mcp#1905), so an element whose id is not in the render did not render
 * (removed, hidden by a condition, or broken), which a stored-data read
 * cannot show. Rendered elements are also checked for faults a data read
 * misses: a widget with no text or media, an image with an empty src or a
 * deleted attachment (wpmcp-pro#794). There is no fixed-width check
 * (wpmcp-pro#795 had one): Elementor caps every px width at its parent
 * (max-width 100% on widgets in containers and columns, min(100%, width) on
 * top-level containers), so a width wider than the viewport never overflows;
 * the #797 browser run measured it (ENG-070).
 *
 * Sits in src/Tools/Context beside Elementor_Token_Scan for the same reason:
 * the WooCommerce flavor prunes src/Tools/Elementor.
 */
final class Elementor_Render_Map
{
    /** At most this many elements are listed. */
    public const LIMIT = 300;

    /** Viewports for the client-side screenshot recipe (wpmcp-pro#796). */
    public const SHOT_VIEWPORTS = [360, 768, 1440];

    /** Widgets that render no text or media by design. */
    private const EMPTY_BY_DESIGN = ['spacer', 'divider', 'menu-anchor', 'e-divider', 'e-youtube'];

    /** Tags that are visible content without any text. */
    private const MEDIA_TAGS = ['img', 'svg', 'video', 'audio', 'iframe', 'picture', 'canvas', 'object', 'embed', 'input', 'select', 'textarea', 'button'];

    /**
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, empty:list<string>, broken_images:list<array{id:string, src:string}>, truncated:bool}|null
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
     * @param list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, settings?:array<array-key, mixed>}> $elements
     * @return array{elements:list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, present:bool}>, missing:list<string>, empty:list<string>, broken_images:list<array{id:string, src:string}>, truncated:bool}
     */
    public static function build(array $elements, string $html): array
    {
        $rendered = array_flip(self::rendered_ids($html));
        $nodes    = self::nodes_by_id($html);

        $out     = [];
        $missing = [];
        $empty   = [];
        $broken  = [];
        foreach (array_slice($elements, 0, self::LIMIT) as $element) {
            $settings = $element['settings'] ?? [];
            unset($element['settings']);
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
        }

        return ['elements' => $out, 'missing' => $missing, 'empty' => $empty, 'broken_images' => $broken, 'truncated' => count($elements) > self::LIMIT];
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
        // An atomic widget can be the media tag itself.
        if (in_array(strtolower($node->tagName), self::MEDIA_TAGS, true)) {
            return false;
        }
        foreach (self::MEDIA_TAGS as $tag) {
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
        $out  = [];
        $imgs = 'img' === strtolower($node->tagName) ? [ $node ] : $node->getElementsByTagName('img');
        foreach ($imgs as $img) {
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
     * The first element carrying each id (data-id, else data-interaction-id),
     * in one pass over the HTML.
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
        $xpath = new \DOMXPath($dom);
        foreach (['data-id', 'data-interaction-id'] as $attribute) {
            $found = $xpath->query('//*[@' . $attribute . ']');
            foreach (false === $found ? [] : $found as $node) {
                if ($node instanceof \DOMElement && ! isset($out[ $node->getAttribute($attribute) ])) {
                    $out[ $node->getAttribute($attribute) ] = $node;
                }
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
            $id       = str_replace(['\\', '"'], ['\\\\', '\\"'], $element['id']);
            $selector = '[data-id="' . $id . '"]';
            // An atomic widget may carry only the interaction id.
            $selectors[ $element['id'] ] = str_starts_with($element['widget_type'], 'e-') ? $selector . ', [data-interaction-id="' . $id . '"]' : $selector;
        }
        return ['url' => $url, 'viewports' => self::SHOT_VIEWPORTS, 'selectors' => $selectors];
    }

    /**
     * The data-id and data-interaction-id values in the HTML.
     *
     * @return list<string>
     */
    public static function rendered_ids(string $html): array
    {
        preg_match_all('/\sdata-(?:interaction-)?id\s*=\s*["\']([A-Za-z0-9_-]+)["\']/', $html, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Depth-first list of the tree's elements.
     *
     * @param array<array-key, mixed> $tree
     * @return list<array{id:string, el_type:string, widget_type:string, hidden_on:list<string>, settings:array<array-key, mixed>}>
     */
    private static function flatten(array $tree): array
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
