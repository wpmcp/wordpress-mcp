<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Summary page tree for an Elementor page's stored `_elementor_data`
 * (wpmcp-pro#460): one row per element, depth first, carrying only id,
 * elType, widgetType, label (the editor's own name for the element), child
 * count and depth. No settings, so a large page reads as a skeleton.
 *
 * The rows stop at MAX_BYTES of encoded output; `omitted` counts the
 * elements left out, so kept plus omitted always equals `node_count`.
 *
 * Lives beside Get_Page_Snapshot, not in src/Tools/Elementor: the WooCommerce
 * flavor prunes that folder and the snapshot ships there. Works on the stored
 * JSON alone and names no Elementor class.
 */
final class Elementor_Tree_Summary
{
    /** Byte budget for the encoded section, about the size of 200 labelled rows. */
    public const MAX_BYTES = 16384;

    /** Deeper nesting than this is not walked (same guard as Elementor_Snapshot_Walk). */
    private const MAX_DEPTH = 64;

    /** Characters of label kept per row. */
    private const LABEL_LENGTH = 80;

    /**
     * @param array<int|string,mixed> $tree The decoded `_elementor_data` list.
     * @return array{nodes: list<array<string,int|string>>, node_count: int, truncated: bool, omitted: int}
     */
    public static function summarize(array $tree): array
    {
        $state = [
            'nodes' => [],
            'count' => 0,
            // The fixed part of the section with the largest counts it can hold.
            'bytes' => strlen('{"nodes":[],"node_count":0000000,"truncated":false,"omitted":0000000}'),
            'full'  => false,
        ];
        self::walk($tree, 1, $state);

        $kept = count($state['nodes']);

        return [
            'nodes'      => $state['nodes'],
            'node_count' => $state['count'],
            'truncated'  => $kept < $state['count'],
            'omitted'    => $state['count'] - $kept,
        ];
    }

    /**
     * @param array<int|string,mixed>                                                      $elements
     * @param array{nodes: list<array<string,int|string>>, count: int, bytes: int, full: bool} $state
     */
    private static function walk(array $elements, int $depth, array &$state): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        foreach ($elements as $element) {
            if (! is_array($element)) {
                continue;
            }

            $children = array_values(array_filter(
                is_array($element['elements'] ?? null) ? $element['elements'] : [],
                'is_array'
            ));

            $state['count']++;
            if (! $state['full']) {
                $row  = self::row($element, count($children), $depth);
                $cost = strlen((string) wp_json_encode($row)) + 1;
                if ($state['bytes'] + $cost <= self::MAX_BYTES) {
                    $state['nodes'][] = $row;
                    $state['bytes']  += $cost;
                } else {
                    // Stop keeping rows at the first one that does not fit, so
                    // the kept rows stay a contiguous start of the page.
                    $state['full'] = true;
                }
            }

            self::walk($children, $depth + 1, $state);
        }
    }

    /**
     * @param array<mixed> $element
     * @return array<string,int|string>
     */
    private static function row(array $element, int $children, int $depth): array
    {
        $row = [
            'id'     => self::scalar($element['id'] ?? ''),
            'elType' => self::scalar($element['elType'] ?? ''),
        ];

        $widget = $element['widgetType'] ?? '';
        if (is_string($widget) && '' !== $widget) {
            $row['widgetType'] = $widget;
        }

        $label = self::label($element);
        if ('' !== $label) {
            $row['label'] = $label;
        }

        $row['children'] = $children;
        $row['depth']    = $depth;

        return $row;
    }

    /**
     * The name the editor shows in the Navigator: `_title` in settings
     * (Elementor 3 and containers) or `editor_settings.title` (Elementor 4
     * atomic elements). Clipped and stripped of markup.
     *
     * @param array<mixed> $element
     */
    private static function label(array $element): string
    {
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $editor   = is_array($element['editor_settings'] ?? null) ? $element['editor_settings'] : [];

        foreach ([$settings['_title'] ?? null, $editor['title'] ?? null] as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $clean = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($candidate)));
            if ('' !== $clean) {
                return mb_strlen($clean) > self::LABEL_LENGTH
                    ? rtrim(mb_substr($clean, 0, self::LABEL_LENGTH - 1)) . "\u{2026}"
                    : $clean;
            }
        }

        return '';
    }

    /** A stored id or type as a string; anything not scalar reads as empty. */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
