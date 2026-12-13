<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads the page-snapshot content sections from an Elementor page's stored
 * `_elementor_data` tree (wpmcp-pro#20), so they describe what the page
 * renders instead of leftover post_content.
 *
 * Elementor 3 widgets keep plain settings; Elementor 4 atomic widgets keep
 * typed props ({"$$type": ..., "value": ...}). Only core and atomic widgets
 * whose settings say what they render are read; a third-party widget is not.
 *
 * Lives beside Get_Page_Snapshot, not in src/Tools/Elementor or
 * src/Tools/Search: the WooCommerce flavor prunes both, and the snapshot
 * ships there. It names no Elementor class and works on the stored JSON alone.
 */
final class Elementor_Snapshot_Walk
{
    /** Elementor nests sections, columns and containers; deeper trees are cut here. */
    private const MAX_DEPTH = 64;

    /**
     * Every element in document order (depth first, as Elementor renders).
     *
     * @param array<int|string,mixed> $tree The decoded `_elementor_data` list.
     * @return list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}>
     */
    public static function elements(array $tree): array
    {
        $out = [];
        self::walk($tree, 0, $out);
        return $out;
    }

    /**
     * Headings in document order: the classic heading widget (title,
     * header_size, default h2) and the Elementor 4 e-heading (title, tag).
     * A heading widget set to a non-heading tag (p, div, span) is not one.
     *
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $elements
     * @return list<array{level:int, text:string, element_id:string}>
     */
    public static function headings(array $elements): array
    {
        $out = [];
        foreach ($elements as $element) {
            $settings = $element['settings'];
            if ('heading' === $element['widget_type']) {
                $tag = is_string($settings['header_size'] ?? null) && '' !== $settings['header_size'] ? $settings['header_size'] : 'h2';
            } elseif ('e-heading' === $element['widget_type']) {
                $tag = self::prop_string($settings['tag'] ?? null);
                $tag = '' !== $tag ? $tag : 'h2';
            } else {
                continue;
            }
            if (1 !== preg_match('/^h([1-6])$/i', $tag, $m)) {
                continue;
            }
            $text = self::text(self::prop_string($settings['title'] ?? null));
            if ('' === $text) {
                continue;
            }
            $out[] = ['level' => (int) $m[1], 'text' => $text, 'element_id' => $element['id']];
        }
        return $out;
    }

    /**
     * Images in document order: the classic image widget (image.url or the
     * attachment's URL; alt from the control, else the attachment's alt, as
     * Elementor renders it) and the Elementor 4 e-image (image.src by URL or
     * attachment id, image.alt).
     *
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $elements
     * @return list<array{src:string, alt:string, location:string, element_id:string}>
     */
    public static function images(array $elements): array
    {
        $out = [];
        foreach ($elements as $element) {
            $image = $element['settings']['image'] ?? null;
            if (! is_array($image)) {
                continue;
            }
            if ('image' === $element['widget_type']) {
                $id  = is_numeric($image['id'] ?? null) ? (int) $image['id'] : 0;
                $src = is_string($image['url'] ?? null) ? $image['url'] : '';
                $alt = is_string($image['alt'] ?? null) ? $image['alt'] : '';
            } elseif ('e-image' === $element['widget_type']) {
                $value  = is_array($image['value'] ?? null) ? $image['value'] : [];
                $prop   = $value['src'] ?? null;
                $source = is_array($prop) && is_array($prop['value'] ?? null) ? $prop['value'] : [];
                $id     = (int) self::prop_string($source['id'] ?? null);
                $src    = self::prop_string($source['url'] ?? null);
                // Elementor 4.3.4 keeps the alt inside src; pages written by
                // older WPMCP releases have it beside src (wpmcp-pro#488).
                $alt = self::prop_string($source['alt'] ?? $value['alt'] ?? null);
            } else {
                continue;
            }
            if ('' === $src && $id > 0) {
                $url = wp_get_attachment_url($id);
                $src = is_string($url) ? $url : '';
            }
            if ('' === $src) {
                continue;
            }
            if ('' === trim($alt) && $id > 0) {
                $meta = get_post_meta($id, '_wp_attachment_image_alt', true);
                $alt  = is_string($meta) ? $meta : '';
            }
            $out[] = ['src' => trim($src), 'alt' => trim($alt), 'location' => 'image', 'element_id' => $element['id']];
        }
        return $out;
    }

    /**
     * Links in document order: button, heading and image widget links
     * (link.url), anchors inside a text-editor's HTML, and the Elementor 4
     * e-button, e-heading and e-image link props (link.destination).
     * internal follows Content_Extractor: relative, or this site's host.
     *
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $elements
     * @return list<array{url:string, text:string, internal:bool, element_id:string}>
     */
    public static function links(array $elements, string $home_host): array
    {
        $out = [];
        foreach ($elements as $element) {
            $settings = $element['settings'];
            $type     = $element['widget_type'];
            $pairs    = [];
            if ('text-editor' === $type) {
                $pairs = self::anchors(self::prop_string($settings['editor'] ?? null));
            } elseif (in_array($type, ['button', 'heading', 'image'], true)) {
                $link = $settings['link'] ?? null;
                $url  = is_array($link) && is_string($link['url'] ?? null) ? $link['url'] : '';
                if ('image' === $type && 'custom' !== ($settings['link_to'] ?? '')) {
                    $url = '';
                }
                $label = 'button' === $type ? ($settings['text'] ?? '') : ('heading' === $type ? ($settings['title'] ?? '') : '');
                $pairs = [[$url, self::text(is_string($label) ? $label : '')]];
            } elseif (in_array($type, ['e-button', 'e-heading', 'e-image'], true)) {
                $prop  = $settings['link'] ?? null;
                $link  = is_array($prop) ? ($prop['value'] ?? null) : null;
                $url   = is_array($link) ? self::prop_string($link['destination'] ?? null) : '';
                $label = 'e-button' === $type ? ($settings['text'] ?? null) : ('e-heading' === $type ? ($settings['title'] ?? null) : null);
                $pairs = [[$url, self::text(self::prop_string($label))]];
            }
            foreach ($pairs as [$url, $text]) {
                $url = trim($url);
                if ('' === $url) {
                    continue;
                }
                $out[] = ['url' => $url, 'text' => $text, 'internal' => self::is_internal($url, $home_host), 'element_id' => $element['id']];
            }
        }
        return $out;
    }

    /** Settings that hold a widget's visible copy, per widget type. */
    private const TEXT_SETTINGS = [
        'heading'     => ['title'],
        'text-editor' => ['editor'],
        'button'      => ['text'],
        'icon-box'    => ['title_text', 'description_text'],
        'image-box'   => ['title_text', 'description_text'],
        'e-heading'   => ['title'],
        'e-paragraph' => ['paragraph'],
        'e-button'    => ['text'],
    ];

    /**
     * Words of visible copy (TEXT_SETTINGS), counted as Content_Extractor
     * counts post_content: whitespace-separated runs of the stripped text.
     *
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $elements
     */
    public static function word_count(array $elements): int
    {
        $words = 0;
        foreach ($elements as $element) {
            foreach (self::TEXT_SETTINGS[ $element['widget_type'] ] ?? [] as $key) {
                $text = self::text(self::prop_string($element['settings'][ $key ] ?? null));
                if ('' === $text) {
                    continue;
                }
                $parts  = preg_split('/\s+/u', $text);
                $words += is_array($parts) ? count($parts) : 0;
            }
        }
        return $words;
    }

    /**
     * href and text of each anchor in an HTML fragment.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function anchors(string $html): array
    {
        if (false === stripos($html, '<a')) {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $dom      = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $out = [];
        foreach ($dom->getElementsByTagName('a') as $node) {
            $out[] = [$node->getAttribute('href'), self::text($node->textContent)];
        }
        return $out;
    }

    /** Content_Extractor's rule: relative (not mailto/tel), or this site's host. */
    private static function is_internal(string $href, string $home_host): bool
    {
        $host = (string) wp_parse_url($href, PHP_URL_HOST);
        if ('' === $host) {
            return 1 !== preg_match('#^(mailto:|tel:)#i', $href);
        }
        return strtolower($host) === strtolower($home_host);
    }

    /**
     * @param array<int|string,mixed> $nodes
     * @param list<array{id:string, el_type:string, widget_type:string, settings:array<array-key,mixed>}> $out
     */
    private static function walk(array $nodes, int $depth, array &$out): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $out[] = [
                'id'          => is_scalar($node['id'] ?? null) ? (string) $node['id'] : '',
                'el_type'     => is_string($node['elType'] ?? null) ? $node['elType'] : '',
                'widget_type' => is_string($node['widgetType'] ?? null) ? $node['widgetType'] : '',
                'settings'    => isset($node['settings']) && is_array($node['settings']) ? $node['settings'] : [],
            ];
            if (isset($node['elements']) && is_array($node['elements'])) {
                self::walk($node['elements'], $depth + 1, $out);
            }
        }
    }

    /**
     * A setting as a string: plain (Elementor 3), a typed string or
     * escaped-html prop (`value` is the string), or an html-v3 prop
     * (`value.content.value`, Elementor 4.0 to 4.2).
     */
    private static function prop_string(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (! is_array($value) || ! array_key_exists('value', $value)) {
            return '';
        }
        $inner = $value['value'];
        if (is_array($inner) && array_key_exists('content', $inner)) {
            return self::prop_string($inner['content']);
        }
        return is_scalar($inner) ? (string) $inner : '';
    }

    /** Markup stripped, entities decoded, whitespace collapsed. */
    private static function text(string $raw): string
    {
        $text = wp_strip_all_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], ' ', $raw), true);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
