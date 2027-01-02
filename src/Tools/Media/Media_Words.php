<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A list of words as one regular expression that shares their common
 * beginnings: photo-1, photo-2 and photos are photo(-(1|2)|s). However many
 * words there are, a place in a text where none begins is left after one
 * look. The longest word is tried first.
 */
final class Media_Words
{
    /** PCRE takes 250 groups inside each other. */
    private const DEEPEST = 100;

    /**
     * @param list<string> $words Without an empty one.
     * @param string       $group How a group opens: "(" for SQL, "(?:" for PHP.
     */
    public static function expression(array $words, string $group): string
    {
        $tree = [];
        foreach ($words as $word) {
            $node  = &$tree;
            $signs = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
            foreach (is_array($signs) ? $signs : str_split($word) as $sign) {
                $node[ 'c' . $sign ] ??= [];
                $node                  = &$node[ 'c' . $sign ];
            }
            $node['end'] = [];
            unset($node);
        }
        $deepest    = 0;
        $expression = self::branches($tree, $group, 0, $deepest);
        if ($deepest <= self::DEEPEST) {
            return $expression;
        }
        usort($words, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $group . implode('|', array_map(static fn (string $word): string => implode('', array_map(self::sign(...), str_split($word))), $words)) . ')';
    }

    /** @param array<mixed> $node Sign => node, and "end" where a word ends. */
    private static function branches(array $node, string $group, int $depth, int &$deepest): string
    {
        $deepest = max($deepest, $depth);
        $ends    = isset($node['end']);
        unset($node['end']);
        if ([] === $node) {
            return '';
        }
        $alone = ! $ends && 1 === count($node);
        $out   = [];
        foreach ($node as $key => $next) {
            $out[] = self::sign(substr((string) $key, 1)) . self::branches(is_array($next) ? $next : [], $group, $depth + ($alone ? 0 : 1), $deepest);
        }

        return $alone ? $out[0] : $group . implode('|', $out) . ')' . ($ends ? '?' : '');
    }

    private static function sign(string $sign): string
    {
        // JSON in JSON writes the backslash of \u00f6 twice, and so on.
        return '\\' === $sign ? '\\\\+' : (string) preg_replace('/[^A-Za-z0-9_\x80-\xFF]/', '\\\\$0', $sign);
    }
}
