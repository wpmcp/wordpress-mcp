<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads the literal design values in Elementor 4 atomic elements for
 * Design_System_Analyzer (wordpress-mcp#1905). An atomic element keeps its
 * look in `styles`: one local class per entry, a list of variants
 * (breakpoint and state), typed props in each. A colour is
 * {"$$type":"color","value":"#abcdef"}, a size
 * {"$$type":"size","value":{"size":32,"unit":"px"}}. A prop bound to a
 * global variable has another $$type, so it is never taken for a literal.
 */
final class Atomic_Style_Scan
{
    private const MAX_DEPTH = 64;

    /**
     * @param array<array-key, mixed> $tree The decoded `_elementor_data` list.
     * @return array{hard:list<array{element_id:string, setting:string, value:string}>, sizes:list<array{mixed, mixed}>, spacing:list<array{mixed, mixed}>}
     */
    public static function scan(array $tree): array
    {
        $out = ['hard' => [], 'sizes' => [], 'spacing' => []];
        self::walk($tree, 0, $out);
        return $out;
    }

    /**
     * @param array<array-key, mixed> $nodes
     * @param array{hard:list<array{element_id:string, setting:string, value:string}>, sizes:list<array{mixed, mixed}>, spacing:list<array{mixed, mixed}>} $out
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
            $id = is_scalar($node['id'] ?? null) ? (string) $node['id'] : '';
            foreach (is_array($node['styles'] ?? null) ? $node['styles'] : [] as $style) {
                foreach (is_array($style) && is_array($style['variants'] ?? null) ? $style['variants'] : [] as $variant) {
                    foreach (is_array($variant) && is_array($variant['props'] ?? null) ? $variant['props'] : [] as $prop => $value) {
                        self::prop($id, (string) $prop, $value, 0, $out);
                    }
                }
            }
            if (is_array($node['elements'] ?? null)) {
                self::walk($node['elements'], $depth + 1, $out);
            }
        }
    }

    /**
     * One prop value, and the typed values nested in it (a background's
     * colour, the four sides of a padding).
     *
     * @param array{hard:list<array{element_id:string, setting:string, value:string}>, sizes:list<array{mixed, mixed}>, spacing:list<array{mixed, mixed}>} $out
     */
    private static function prop(string $id, string $prop, mixed $value, int $depth, array &$out): void
    {
        if (! is_array($value) || $depth > self::MAX_DEPTH) {
            return;
        }
        $type  = $value['$$type'] ?? null;
        $inner = $value['value'] ?? null;
        if (('color' === $type || ('string' === $type && 'font-family' === $prop)) && is_string($inner) && '' !== trim($inner)) {
            $out['hard'][] = ['element_id' => $id, 'setting' => 'styles.' . $prop, 'value' => $inner];
            return;
        }
        if ('size' === $type && is_array($inner)) {
            $size = [$inner['size'] ?? '', $inner['unit'] ?? 'px'];
            if ('font-size' === $prop) {
                $out['sizes'][] = $size;
            } elseif (1 === preg_match('/^(margin|padding|gap|row-gap|column-gap)(-|$)/', $prop)) {
                $out['spacing'][] = $size;
            }
            return;
        }
        foreach ($value as $nested) {
            self::prop($id, $prop, $nested, $depth + 1, $out);
        }
    }
}
