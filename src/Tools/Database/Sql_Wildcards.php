<?php

declare(strict_types=1);

namespace WPMCP\Tools\Database;

if (! defined('ABSPATH')) {
    exit;
}

/** Tells which table the star of a p.* belongs to, for the guards of the query tool. */
final class Sql_Wildcards
{
    /**
     * Whether the star at $i is p.* where p can only be a table that passes
     * $is_safe: each place that does not use p as a qualifier is "<table> p"
     * or "<table> AS p", or that table itself in a FROM or JOIN.
     *
     * @param list<array{0: string, 1: string}> $code    Tokens without comments.
     * @param callable(string): bool            $is_safe Takes a lower case name.
     */
    public static function only_from(array $code, int $i, callable $is_safe): bool
    {
        if ($i < 2 || [ 'p', '.' ] !== $code[ $i - 1 ] || 'id' !== $code[ $i - 2 ][0]) {
            return false;
        }
        $name  = $code[ $i - 2 ][1];
        $bound = false;
        foreach ($code as $at => $token) {
            if ([ 'id', $name ] !== $token || [ 'p', '.' ] === ($code[ $at + 1 ] ?? null)) {
                continue;
            }
            $before = $code[ $at - 1 ] ?? null;
            $before = [ 'id', 'as' ] === $before ? ($code[ $at - 2 ] ?? null) : $before;
            if (in_array($before, [ [ 'id', 'from' ], [ 'id', 'join' ] ], true) ? ! $is_safe($name) : ('id' !== ($before[0] ?? '') || ! $is_safe($before[1]))) {
                return false;
            }
            $bound = true;
        }

        return $bound;
    }
}
