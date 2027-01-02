<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place that compares names the way a database server may. PHP's
 * strtolower() knows a to z only. A server also lowers other letters, reads
 * two of them as plain i and k, and compares some names without regard to
 * accents.
 */
final class Sql_Names
{
    /** Letters a server lowers to a plain one: capital dotted I and the Kelvin sign. */
    private const FOLDED = [ "\u{130}" => 'i', "\u{212A}" => 'k' ];

    /**
     * $name in lower case. The letters of FOLDED stay as they are, so that a
     * guard never takes them for the plain letter without noticing.
     */
    public static function lower(string $name): string
    {
        if (self::is_ascii($name) || ! function_exists('mb_strtolower') || 1 !== preg_match('//u', $name)) {
            return strtolower($name);
        }
        $parts = preg_split('/([' . implode('', array_keys(self::FOLDED)) . '])/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) {
            return strtolower($name);
        }

        return implode('', array_map(static fn (string $part): string => isset(self::FOLDED[ $part ]) ? $part : mb_strtolower($part, 'UTF-8'), $parts));
    }

    /** Whether a server may take the two lower case names for the same one: the same letters, where one that is not plain may stand for any. */
    public static function alike(string $one, string $other): bool
    {
        if ($one === $other) {
            return true;
        }
        if (self::is_ascii($one) && self::is_ascii($other)) {
            return false;
        }
        $one   = self::letters($one);
        $other = self::letters($other);
        if (count($one) !== count($other)) {
            return false;
        }
        foreach ($one as $at => $letter) {
            if ($letter !== $other[ $at ] && self::is_ascii($letter) && self::is_ascii($other[ $at ])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The names of $live each of $identifiers can stand for.
     *
     * @param list<string> $identifiers In lower case, see lower().
     * @param list<string> $live        As the server lists them.
     * @return array<string, list<string>>
     */
    public static function resolve(array $identifiers, array $live): array
    {
        $exact = [];
        $odd   = [];
        foreach ($live as $name) {
            $lower             = self::lower($name);
            $exact[ $lower ][] = $name;
            if (! self::is_ascii($lower)) {
                $odd[] = $name;
            }
        }
        $found = [];
        foreach ($identifiers as $identifier) {
            $names = $exact[ $identifier ] ?? array_values(array_filter(self::is_ascii($identifier) ? $odd : $live, static fn (string $name): bool => self::alike($identifier, self::lower($name))));
            if ([] !== $names) {
                $found[ $identifier ] = $names;
            }
        }

        return $found;
    }

    /**
     * The first identifier the server may read as another name than the one
     * written, or null. A name the server lists as written is clear.
     *
     * @param list<string> $identifiers In lower case, see lower().
     * @param list<string> $live        As the server lists them.
     */
    public static function unclear(array $identifiers, array $live): ?string
    {
        $odd = array_values(array_filter($identifiers, static fn (string $name): bool => ! self::is_ascii($name)));
        if ([] === $odd) {
            return null;
        }
        $real = array_fill_keys(array_map([ self::class, 'lower' ], $live), true);
        foreach ($odd as $name) {
            if (! isset($real[ $name ]) && (self::is_ascii(strtr($name, self::FOLDED)) || [] !== self::resolve([ $name ], $live))) {
                return $name;
            }
        }

        return null;
    }

    private static function is_ascii(string $text): bool
    {
        return 1 !== preg_match('/[\x80-\xFF]/', $text);
    }

    /** @return list<string> */
    private static function letters(string $text): array
    {
        $letters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($letters) ? $letters : str_split($text);
    }
}
