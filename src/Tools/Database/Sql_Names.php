<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place that compares the names of tables, views, databases and
 * columns the way a database server does. Functions have their own rule, see
 * Sql_Catalog::routines_named().
 *
 * Measured on 2 January 2027 on MySQL 8.4.0 and MariaDB 10.11.20, for every
 * code point from U+0080 to U+10FFFF, Chinese, Japanese and Korean included:
 * the query used the name a?b with the character in place of "?", quoted and
 * bare, and the server had a column, table or database for each name with one
 * plain character (a to z, 0 to 9, _ and $) there, for columns and tables
 * also none or any two letters. Only the two of FOLDED found one. MySQL folds
 * them in all three sorts of name, MariaDB in tables and databases. For all
 * other letters, lower case on both servers is PHP's simple lower case.
 */
final class Sql_Names
{
    /** Letters a server lowers to a plain one: capital dotted I and the Kelvin sign. */
    private const FOLDED = [ "\u{130}" => 'i', "\u{212A}" => 'k' ];

    /** $name in lower case. The letters of FOLDED stay as they are, see plain(). */
    public static function lower(string $name): string
    {
        if (self::is_ascii($name) || ! function_exists('mb_convert_case') || 1 !== preg_match('//u', $name)) {
            return strtolower($name);
        }
        $parts = preg_split('/([' . implode('', array_keys(self::FOLDED)) . '])/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) {
            return strtolower($name);
        }

        // Simple: the full rules give a sigma at the end of a word a form of its own, which the server does not.
        return implode('', array_map(static fn (string $part): string => isset(self::FOLDED[ $part ]) ? $part : mb_convert_case($part, MB_CASE_LOWER_SIMPLE, 'UTF-8'), $parts));
    }

    /** $text with the plain letter in place of each of FOLDED. */
    public static function plain(string $text): string
    {
        return strtr($text, self::FOLDED);
    }

    /** Whether a server may take the two for the same name. */
    public static function same(string $one, string $other): bool
    {
        return self::plain(self::lower($one)) === self::plain(self::lower($other));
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
        $names = [];
        foreach ($live as $name) {
            $names[ self::plain(self::lower($name)) ][] = $name;
        }
        $found = [];
        foreach ($identifiers as $identifier) {
            $plain = self::plain($identifier);
            if (isset($names[ $plain ])) {
                $found[ $identifier ] = $names[ $plain ];
            }
        }

        return $found;
    }

    public static function is_ascii(string $text): bool
    {
        return 1 !== preg_match('/[\x80-\xFF]/', $text);
    }
}
