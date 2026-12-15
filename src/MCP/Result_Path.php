<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The small path grammar for picking fields out of a tool result
 * (issue #1135, shared with run-plan #1133). No JMESPath dependency.
 *
 * A path is a key followed by any number of steps:
 *
 *  - `.key`    a field of a record;
 *  - `[n]`     the n-th item of a list (0-based);
 *  - `[*]`     every item of a list (or every value of a record), so the
 *              rest of the path runs once per item and yields a list;
 *  - `{a,b}`   a field pick, last step only: the record cut down to those
 *              fields (on its own or after `.`).
 *
 * Examples: `total`, `items[*].id`, `items[0].meta.color`,
 * `items[*]{id,total}`, `[*].id` (a top-level list).
 *
 * Resolution rules, chosen so a typo is never silently empty:
 *
 *  - a missing key is a miss, except under `[*]`, where an item that lacks
 *    the key yields null as long as at least one item has it (records in a
 *    list often have optional fields); when every item misses, so does the
 *    path;
 *  - a pick keeps the fields that exist and misses only when none do;
 *  - `[n]` past the end of a list, a key on a list and an index on a record
 *    are misses.
 *
 * A miss is a WP_Error (code wpmcp_select_path) whose message and data
 * name the path, the prefix where it failed and the fields that exist
 * there (issue #1710), so the caller can correct the path in one try.
 *
 * @phpstan-type Step array{kind: string, key: string, index: int, names: list<string>}
 * @phpstan-type Resolved array{ok: bool, value: mixed, at: string, reason: string, available: list<string>}
 */
final class Result_Path
{
    public const ERROR_SYNTAX = 'wpmcp_select_syntax';
    public const ERROR_PATH   = 'wpmcp_select_path';

    /** How many field names a miss lists before it says "and N more". */
    private const MAX_NAMED_FIELDS = 25;

    /**
     * Parse a path into steps of kind key, index, all or pick.
     *
     * @return list<Step>|\WP_Error
     */
    public static function parse(string $path): array|\WP_Error
    {
        $path  = trim($path);
        $len   = strlen($path);
        $steps = [];
        if (0 === $len) {
            return self::syntax($path, 'the path is empty');
        }

        $i = 0;
        while ($i < $len) {
            $last = [] === $steps ? '' : $steps[count($steps) - 1]['kind'];
            if ('pick' === $last) {
                return self::syntax($path, 'a field pick {...} must be the last step');
            }
            $c = $path[$i];
            if ('[' === $c || '{' === $c) {
                $close = strpos($path, '[' === $c ? ']' : '}', $i);
                if (false === $close) {
                    return self::syntax($path, sprintf('unclosed "%s"', $c));
                }
                $inner = trim(substr($path, $i + 1, $close - $i - 1));
                $step  = '[' === $c ? self::bracket($inner) : self::pick($inner);
                if (is_string($step)) {
                    return self::syntax($path, $step);
                }
                $steps[] = $step;
                $i       = $close + 1;
                continue;
            }
            if ('.' === $c) {
                if ([] === $steps) {
                    return self::syntax($path, 'a path cannot start with "."');
                }
                ++$i;
                if ($i < $len && '{' === $path[$i]) {
                    continue;
                }
            } elseif ([] !== $steps) {
                return self::syntax($path, sprintf('expected ".", "[" or "{" at position %d', $i));
            }
            $start = $i;
            while ($i < $len && false === strpos('.[]{},', $path[$i])) {
                ++$i;
            }
            $name = trim(substr($path, $start, $i - $start));
            if (! self::is_key($name)) {
                return self::syntax($path, sprintf('expected a field name at position %d', $start));
            }
            $steps[] = self::step('key', $name);
        }

        return $steps;
    }

    /**
     * The value at $path in $data, or a WP_Error when the path is malformed
     * or does not resolve.
     */
    public static function get(mixed $data, string $path): mixed
    {
        $steps = self::parse($path);
        if ($steps instanceof \WP_Error) {
            return $steps;
        }

        $resolved = self::resolve($data, $steps, 0, '');
        if (! $resolved['ok']) {
            return self::miss($path, $resolved);
        }

        return $resolved['value'];
    }

    /**
     * Apply several paths: a record keyed by each path with its value, or
     * the first WP_Error.
     *
     * @param list<string> $paths
     * @return array<string,mixed>|\WP_Error
     */
    public static function select(mixed $data, array $paths): array|\WP_Error
    {
        $out = [];
        foreach ($paths as $path) {
            $value = self::get($data, $path);
            if ($value instanceof \WP_Error) {
                return $value;
            }
            $out[$path] = $value;
        }

        return $out;
    }

    /**
     * Walk $steps from index $i.
     *
     * @param list<Step> $steps
     * @return Resolved
     */
    private static function resolve(mixed $value, array $steps, int $i, string $at): array
    {
        if (! isset($steps[$i])) {
            return self::found($value);
        }

        $value = self::plain($value);
        $step  = $steps[$i];

        if ('index' === $step['kind']) {
            $n = $step['index'];
            if (! is_array($value) || ! array_is_list($value)) {
                return self::fail($at, sprintf('[%d] needs a list; the value here is %s', $n, self::kind($value)), $value);
            }
            if (! array_key_exists($n, $value)) {
                return self::fail($at, sprintf('[%d] is past the end of a list of %d', $n, count($value)), $value);
            }
            return self::resolve($value[$n], $steps, $i + 1, $at . '[' . $n . ']');
        }

        if ('all' === $step['kind']) {
            if (! is_array($value)) {
                return self::fail($at, sprintf('[*] needs a list; the value here is %s', self::kind($value)), $value);
            }
            $items  = [];
            $first  = null;
            $misses = 0;
            foreach (array_values($value) as $item) {
                $sub     = self::resolve($item, $steps, $i + 1, $at . '[*]');
                $first   = $sub['ok'] ? $first : ($first ?? $sub);
                $misses += $sub['ok'] ? 0 : 1;
                $items[] = $sub['ok'] ? $sub['value'] : null;
            }
            if (null !== $first && count($items) === $misses) {
                return $first;
            }
            return self::found($items);
        }

        if (! is_array($value) || array_is_list($value) && [] !== $value) {
            $what = 'pick' === $step['kind'] ? 'a field pick needs a record' : sprintf('no field "%s"', $step['key']);
            return self::fail($at, sprintf('%s; the value here is %s', $what, self::kind($value)), $value);
        }

        if ('pick' === $step['kind']) {
            $picked = array_intersect_key($value, array_flip($step['names']));
            if ([] === $picked) {
                return self::fail($at, sprintf('none of the fields %s', implode(', ', $step['names'])), $value);
            }
            return self::found($picked);
        }

        if (! array_key_exists($step['key'], $value)) {
            return self::fail($at, sprintf('no field "%s"', $step['key']), $value);
        }

        return self::resolve($value[$step['key']], $steps, $i + 1, '' === $at ? $step['key'] : $at . '.' . $step['key']);
    }

    /** @return Step|string a step, or the reason the bracket is invalid */
    private static function bracket(string $inner): array|string
    {
        if ('*' === $inner) {
            return self::step('all');
        }
        if (1 === preg_match('/^\d+$/', $inner)) {
            return self::step('index', '', (int) $inner);
        }

        return sprintf('"[%s]" is not [n] or [*]', $inner);
    }

    /** @return Step|string a step, or the reason the pick is invalid */
    private static function pick(string $inner): array|string
    {
        $names = array_map('trim', explode(',', $inner));
        foreach ($names as $name) {
            if (! self::is_key($name)) {
                return sprintf('"%s" is not a field name in the pick', $name);
            }
        }

        return self::step('pick', '', 0, $names);
    }

    /**
     * @param list<string> $names
     * @return Step
     */
    private static function step(string $kind, string $key = '', int $index = 0, array $names = []): array
    {
        return ['kind' => $kind, 'key' => $key, 'index' => $index, 'names' => $names];
    }

    /** @return Resolved */
    private static function found(mixed $value): array
    {
        return ['ok' => true, 'value' => $value, 'at' => '', 'reason' => '', 'available' => []];
    }

    /** @return Resolved */
    private static function fail(string $at, string $reason, mixed $value): array
    {
        $available = is_array($value) && ! array_is_list($value) ? array_map('strval', array_keys($value)) : [];

        return ['ok' => false, 'value' => null, 'at' => $at, 'reason' => $reason, 'available' => $available];
    }

    /**
     * Objects as arrays, so a JsonSerializable or stdClass result walks the
     * same way a decoded array does.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }

        return is_object($value) ? get_object_vars($value) : $value;
    }

    /** @param Resolved $resolved */
    private static function miss(string $path, array $resolved): \WP_Error
    {
        $where     = '' === $resolved['at'] ? 'the top of the result' : '"' . $resolved['at'] . '"';
        $available = $resolved['available'];
        $fields    = [] === $available ? '' : sprintf(
            ' Fields there: %s%s.',
            implode(', ', array_slice($available, 0, self::MAX_NAMED_FIELDS)),
            count($available) > self::MAX_NAMED_FIELDS ? sprintf(' and %d more', count($available) - self::MAX_NAMED_FIELDS) : ''
        );

        return new \WP_Error(
            self::ERROR_PATH,
            sprintf('select path "%s" did not resolve at %s: %s.%s', $path, $where, $resolved['reason'], $fields),
            [
                'path'      => $path,
                'at'        => $resolved['at'],
                'available' => $resolved['available'],
            ]
        );
    }

    private static function syntax(string $path, string $reason): \WP_Error
    {
        return new \WP_Error(
            self::ERROR_SYNTAX,
            sprintf('select path "%s" is not valid: %s. Use dot paths with [n], [*] and a final {a,b} pick, e.g. items[*].id.', $path, $reason),
            ['path' => $path]
        );
    }

    private static function is_key(string $name): bool
    {
        return '' !== $name && 1 !== preg_match('/[\s.\[\]{},]/', $name);
    }

    private static function kind(mixed $value): string
    {
        if (is_array($value)) {
            return array_is_list($value) && [] !== $value ? 'a list' : 'a record';
        }

        return null === $value ? 'null' : 'a ' . gettype($value);
    }
}
