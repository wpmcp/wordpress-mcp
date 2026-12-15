<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * max_items and max_bytes for call-tool results (issue #1135, child #1711).
 *
 * Applied after the tool ran (and after select), so no tool changes and no
 * permission impact. max_items cuts every list in the result to that many
 * items. max_bytes then halves the longest list, and once no list has more
 * than one item, the longest string, until the JSON fits.
 *
 * A result that needed no cut comes back unchanged. A cut result comes back
 * as `result` next to `truncated`: a note saying how to get the rest and,
 * per cut place, how much is shown, so the caller never mistakes a page for
 * the whole answer.
 *
 * @phpstan-type Cuts array<string,string>
 */
final class Result_Limits
{
    /** The smallest max_bytes accepted: room for the note and some data. */
    public const MIN_BYTES = 512;

    /** Strings are never cut below this many characters. */
    private const MIN_STRING = 64;

    /** Safety stop for the max_bytes loop. */
    private const MAX_ROUNDS = 200;

    public const NOTE = 'Result cut by max_items or max_bytes. Get the rest with the tool\'s own paging arguments (page, per_page, offset or limit; see get-tool-schema), or keep fewer fields with select.';

    /**
     * The limits from call-tool arguments: [max_items, max_bytes], 0 for
     * not set, or a WP_Error for a value out of range.
     *
     * @param array<mixed> $args
     * @return array{0:int,1:int}|\WP_Error
     */
    public static function parse(array $args): array|\WP_Error
    {
        $items = self::whole($args['max_items'] ?? null, 0);
        $bytes = self::whole($args['max_bytes'] ?? null, 0);
        if (isset($args['max_items']) && $items < 1) {
            return new \WP_Error('wpmcp_call_tool_invalid', 'max_items must be a whole number of at least 1.');
        }
        if (isset($args['max_bytes']) && $bytes < self::MIN_BYTES) {
            return new \WP_Error('wpmcp_call_tool_invalid', sprintf('max_bytes must be a whole number of at least %d.', self::MIN_BYTES));
        }

        return [$items, $bytes];
    }

    /** A whole number from an int or a digit string; -1 for anything else, $default for null. */
    private static function whole(mixed $value, int $default): int
    {
        if (null === $value) {
            return $default;
        }
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : -1;
    }

    /**
     * The result within the limits; unchanged when it already fits.
     */
    public static function apply(mixed $result, int $max_items, int $max_bytes): mixed
    {
        if ($result instanceof \WP_Error || 0 === $max_items && 0 === $max_bytes) {
            return $result;
        }

        $data = self::plain($result);
        $cuts = [];
        if ($max_items > 0) {
            $data = self::cut_lists($data, $max_items, '', $cuts);
        }
        if ($max_bytes > 0) {
            $data = self::fit_bytes($data, $max_bytes, $cuts);
        }

        if ([] === $cuts) {
            return $result;
        }

        return [
            'result'    => $data,
            'truncated' => ['note' => self::NOTE, 'cut' => $cuts],
        ];
    }

    /**
     * @param Cuts $cuts
     */
    private static function cut_lists(mixed $value, int $max, string $path, array &$cuts): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $is_list = array_is_list($value);
        if ($is_list && count($value) > $max) {
            self::note($cuts, $path, $max, count($value), 'items');
            $value = array_slice($value, 0, $max);
        }
        foreach ($value as $key => $child) {
            $value[$key] = self::cut_lists($child, $max, self::child_path($path, $key, $is_list), $cuts);
        }

        return $value;
    }

    /**
     * @param Cuts $cuts
     */
    private static function fit_bytes(mixed $data, int $max_bytes, array &$cuts): mixed
    {
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            // The note travels with the data, so it counts too.
            $size = strlen((string) wp_json_encode(['result' => $data, 'truncated' => ['note' => self::NOTE, 'cut' => $cuts]]));
            if ($size <= $max_bytes) {
                break;
            }
            $list = self::longest($data, [], '', 'list');
            if (null !== $list && $list['size'] > 1 && is_array($list['value'])) {
                $keep = intdiv($list['size'], 2);
                $data = self::replace($data, $list['keys'], array_slice($list['value'], 0, $keep));
                self::note($cuts, $list['path'], $keep, $list['size'], 'items');
                continue;
            }
            $string = self::longest($data, [], '', 'string');
            if (null === $string || $string['size'] <= self::MIN_STRING || ! is_string($string['value'])) {
                break;
            }
            $keep = max(self::MIN_STRING, intdiv($string['size'], 2));
            $data = self::replace($data, $string['keys'], mb_substr($string['value'], 0, $keep));
            self::note($cuts, $string['path'], $keep, $string['size'], 'characters');
        }

        return $data;
    }

    /**
     * The longest list (by items) or string (by characters) in $value.
     *
     * @param list<int|string> $keys
     * @return array{keys: list<int|string>, path: string, size: int, value: mixed}|null
     */
    private static function longest(mixed $value, array $keys, string $path, string $kind): ?array
    {
        $best = null;
        if ('string' === $kind && is_string($value)) {
            $best = ['keys' => $keys, 'path' => $path, 'size' => mb_strlen($value), 'value' => $value];
        }
        if (! is_array($value)) {
            return $best;
        }
        $is_list = array_is_list($value);
        if ('list' === $kind && $is_list && [] !== $value) {
            $best = ['keys' => $keys, 'path' => $path, 'size' => count($value), 'value' => $value];
        }
        foreach ($value as $key => $child) {
            $found = self::longest($child, [...$keys, $key], self::child_path($path, $key, $is_list), $kind);
            if (null !== $found && (null === $best || $found['size'] > $best['size'])) {
                $best = $found;
            }
        }

        return $best;
    }

    /**
     * $data with the value at $keys replaced.
     *
     * @param list<int|string> $keys
     */
    private static function replace(mixed $data, array $keys, mixed $value): mixed
    {
        if ([] === $keys || ! is_array($data)) {
            return $value;
        }
        $key        = array_shift($keys);
        $data[$key] = self::replace($data[$key] ?? null, $keys, $value);

        return $data;
    }

    /**
     * Record a cut under the path in the select grammar, list indexes
     * written as [*]; the largest original size wins when a path repeats.
     *
     * @param Cuts $cuts
     */
    private static function note(array &$cuts, string $path, int $shown, int $total, string $unit): void
    {
        $label = '' === $path ? '(top level)' : $path;
        $prior = isset($cuts[$label]) && 1 === preg_match('/ of (\d+) /', $cuts[$label], $m) ? (int) $m[1] : 0;
        $cuts[$label] = sprintf('%d of %d %s shown', $shown, max($total, $prior), $unit);
    }

    private static function child_path(string $path, int|string $key, bool $is_list): string
    {
        if ($is_list) {
            return $path . '[*]';
        }

        return '' === $path ? (string) $key : $path . '.' . $key;
    }

    /**
     * Objects as arrays, so a JsonSerializable or stdClass result is cut the
     * same way a decoded array is.
     */
    private static function plain(mixed $value): mixed
    {
        $json = wp_json_encode($value);

        return false === $json ? $value : json_decode($json, true);
    }
}
