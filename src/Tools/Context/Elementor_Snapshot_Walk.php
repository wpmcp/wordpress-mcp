<?php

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
            if (! preg_match('/^h([1-6])$/i', $tag, $m)) {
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
