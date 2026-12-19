<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps the empty JSON objects of a stored `_elementor_data` tree through a
 * write (wpmcp-pro#253, #561, #563).
 *
 * The tools decode the page into PHP arrays, where `{}` and `[]` are the same
 * empty array, so re-encoding the tree stored every empty object as an empty
 * list: an unknown or future prop such as `{"$$type":"x","value":{}}` came
 * back as `"value":[]`. paths() records, per element id, where the stored
 * tree holds an empty object; restore() turns an empty array at such a place
 * back into an object before the tree is encoded. Places are keyed by the
 * element id, not by position, so inserting, moving or deleting elements
 * cannot move a restore onto a different element; a place that no longer
 * exists, or no longer holds an empty value, is left alone. An element's own
 * empty fields, such as `"settings":{}`, are not restored: Elementor's save
 * takes them as arrays only (wpmcp-pro#1114).
 * @api pro
 */
final class Elementor_Empty_Objects
{
    /**
     * Element id => paths (keys from the element down, child elements
     * excluded) of the empty objects the stored page holds.
     *
     * @return array<string, list<list<string>>>
     * @api pro
     */
    public static function stored_paths(int $post_id): array
    {
        return self::paths(get_post_meta($post_id, '_elementor_data', true));
    }

    /**
     * @param mixed $raw The stored meta: a JSON string (anything else holds no objects).
     * @return array<string, list<list<string>>>
     * @api pro
     */
    public static function paths(mixed $raw): array
    {
        if (! is_string($raw) || (false === strpos($raw, '{}') && 1 !== preg_match('/\{\s+\}/', $raw))) {
            return [];
        }
        $tree = json_decode($raw, false);
        if (! is_array($tree)) {
            return [];
        }
        $paths = [];
        self::collect_elements($tree, $paths);
        return $paths;
    }

    /**
     * The tree with an empty array turned into an object wherever the stored
     * page held an empty object for the same element.
     *
     * @param array<array-key, mixed>           $elements
     * @param array<string, list<list<string>>> $paths From paths() or stored_paths().
     * @return array<array-key, mixed>
     * @api pro
     */
    public static function restore(array $elements, array $paths): array
    {
        if ([] === $paths) {
            return $elements;
        }
        foreach ($elements as $i => $element) {
            if (! is_array($element)) {
                continue;
            }
            $id = isset($element['id']) && is_string($element['id']) ? $element['id'] : null;
            if (null !== $id && isset($paths[ $id ])) {
                foreach ($paths[ $id ] as $path) {
                    $restored = self::object_at($element, $path);
                    $element  = is_array($restored) ? $restored : $element;
                }
            }
            if (isset($element['elements']) && is_array($element['elements'])) {
                $element['elements'] = self::restore($element['elements'], $paths);
            }
            $elements[ $i ] = $element;
        }
        return $elements;
    }

    /**
     * @param array<array-key, mixed>           $elements Decoded with objects.
     * @param array<string, list<list<string>>> $paths
     */
    private static function collect_elements(array $elements, array &$paths): void
    {
        foreach ($elements as $element) {
            if (! is_object($element)) {
                continue;
            }
            $id = isset($element->id) && is_string($element->id) ? $element->id : null;
            if (null !== $id) {
                $found = [];
                foreach (get_object_vars($element) as $key => $value) {
                    if ('elements' === (string) $key) {
                        continue;
                    }
                    // An element's own fields (settings; styles,
                    // editor_settings and interactions on atomic elements)
                    // are arrays to Elementor, whose save type-hints them:
                    // an empty one stored as {} (imports, hand-made JSON)
                    // stays an empty array, as Elementor itself stores it
                    // (wpmcp-pro#1114). Empty objects inside them are kept.
                    if (is_object($value) && [] === get_object_vars($value)) {
                        continue;
                    }
                    self::collect_value($value, [ (string) $key ], $found);
                }
                if ([] !== $found) {
                    $paths[ $id ] = array_merge($paths[ $id ] ?? [], $found);
                }
            }
            if (isset($element->elements) && is_array($element->elements)) {
                self::collect_elements($element->elements, $paths);
            }
        }
    }

    /**
     * @param list<string>       $path
     * @param list<list<string>> $found
     */
    private static function collect_value(mixed $value, array $path, array &$found): void
    {
        if (is_object($value)) {
            $vars = get_object_vars($value);
            if ([] === $vars) {
                $found[] = $path;
                return;
            }
            foreach ($vars as $key => $child) {
                self::collect_value($child, array_merge($path, [ (string) $key ]), $found);
            }
        } elseif (is_array($value)) {
            foreach ($value as $key => $child) {
                self::collect_value($child, array_merge($path, [ (string) $key ]), $found);
            }
        }
    }

    /** @param list<string> $path */
    private static function object_at(mixed $node, array $path): mixed
    {
        if ([] === $path) {
            return [] === $node ? new \stdClass() : $node;
        }
        if (! is_array($node)) {
            return $node;
        }
        $key = array_shift($path);
        if (! array_key_exists($key, $node)) {
            return $node;
        }
        $node[ $key ] = self::object_at($node[ $key ], $path);
        return $node;
    }
}
