<?php

declare(strict_types=1);

namespace WPMCP\Tools\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The element-level diff between an Elementor tree on a live post and on its
 * stage (wpmcp-pro#841): element ids added and removed, in document order,
 * and for an element on both, the settings keys whose values differ (a
 * changed widget type counts as the key widgetType).
 */
final class Stage_Diff
{
    /**
     * @param array<mixed> $live
     * @param array<mixed> $staged
     * @return array{added: list<string>, removed: list<string>, changed: array<string, list<string>>}
     */
    public static function elements(array $live, array $staged): array
    {
        $before = self::flatten($live);
        $after  = self::flatten($staged);

        $changed = [];
        foreach (array_intersect_key($after, $before) as $id => $element) {
            $keys = self::changed_keys($before[ $id ], $element);
            if ([] !== $keys) {
                $changed[ $id ] = $keys;
            }
        }

        return [
            'added'   => array_map('strval', array_keys(array_diff_key($after, $before))),
            'removed' => array_map('strval', array_keys(array_diff_key($before, $after))),
            'changed' => $changed,
        ];
    }

    /**
     * @param array{type: string, settings: array<mixed>} $before
     * @param array{type: string, settings: array<mixed>} $after
     * @return list<string>
     */
    private static function changed_keys(array $before, array $after): array
    {
        $keys = [];
        foreach (array_unique(array_merge(array_keys($before['settings']), array_keys($after['settings']))) as $key) {
            if (($before['settings'][ $key ] ?? null) !== ($after['settings'][ $key ] ?? null)) {
                $keys[] = is_string($key) ? $key : (string) $key;
            }
        }
        sort($keys);
        if ($before['type'] !== $after['type']) {
            array_unshift($keys, 'widgetType');
        }
        return $keys;
    }

    /**
     * Every element of a tree by id, in document order.
     *
     * @param array<mixed> $elements
     * @return array<string, array{type: string, settings: array<mixed>}>
     */
    private static function flatten(array $elements): array
    {
        $out = [];
        foreach ($elements as $element) {
            if (! is_array($element) || ! isset($element['id']) || ! is_scalar($element['id'])) {
                continue;
            }
            $type     = $element['widgetType'] ?? $element['elType'] ?? '';
            $settings = $element['settings'] ?? [];
            $out[ (string) $element['id'] ] = [
                'type'     => is_string($type) ? $type : '',
                'settings' => is_array($settings) ? $settings : [],
            ];
            $children = $element['elements'] ?? [];
            if (is_array($children)) {
                $out += self::flatten($children);
            }
        }
        return $out;
    }
}
