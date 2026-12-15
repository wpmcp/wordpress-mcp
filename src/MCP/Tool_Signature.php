<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A one-line call signature from a tool's input schema (issue #1131,
 * child #1677), for list-tools search hits, so an agent can write the call
 * without a get-tool-schema round trip:
 *
 *   get-orders(customer_id: int, status?: "pending"|"completed", limit?: int = 20)
 *
 * Required arguments come first, then optional ones (marked `?`), each in
 * schema order. Types: int, number, string, bool, `T[]` for arrays, `{...}`
 * for objects, `a|b` for unions and `any` when the schema says nothing.
 * Enums are listed as JSON values and defaults follow `=`.
 *
 * A signature never exceeds $max bytes: when it would, enums collapse to
 * their type first, then defaults go, then trailing optional arguments
 * become `...`. The full schema stays one get-tool-schema call away.
 */
final class Tool_Signature
{
    /** The byte ceiling for one signature. */
    public const MAX_BYTES = 300;

    /** Enums longer than this show their first values and `...`. */
    private const MAX_ENUM = 6;

    /** @param array<mixed> $schema the tool's input schema. */
    public static function of(string $name, array $schema, int $max = self::MAX_BYTES): string
    {
        $short = str_starts_with($name, 'wpmcp/') ? substr($name, 6) : $name;
        $args  = self::args($schema);

        foreach ([[true, true], [false, true], [false, false]] as [$enums, $defaults]) {
            $line = self::render($short, $args, $enums, $defaults, count($args));
            if (strlen($line) <= $max) {
                return $line;
            }
        }

        for ($keep = count($args) - 1; $keep >= 0; $keep--) {
            $line = self::render($short, $args, false, false, $keep);
            if (strlen($line) <= $max) {
                return $line;
            }
        }

        return substr($short, 0, max(0, $max - 5)) . '(...)';
    }

    /**
     * Each argument: name, required, type, enum text and default text.
     *
     * @param array<mixed> $schema
     * @return list<array{name: string, required: bool, type: string, enum: string, default: string}>
     */
    private static function args(array $schema): array
    {
        $props    = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        $required = isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : [];

        $first = [];
        $later = [];
        foreach ($props as $prop => $spec) {
            $spec = is_array($spec) ? $spec : [];
            $arg  = [
                'name'     => (string) $prop,
                'required' => in_array($prop, $required, true),
                'type'     => self::type($spec),
                'enum'     => self::enum($spec),
                'default'  => array_key_exists('default', $spec) ? self::json($spec['default']) : '',
            ];
            if ($arg['required']) {
                $first[] = $arg;
            } else {
                $later[] = $arg;
            }
        }

        return [...$first, ...$later];
    }

    /** @param array<mixed> $spec */
    private static function type(array $spec): string
    {
        foreach (['oneOf', 'anyOf'] as $union) {
            if (isset($spec[$union]) && is_array($spec[$union])) {
                $types = [];
                foreach ($spec[$union] as $branch) {
                    $types[] = self::type(is_array($branch) ? $branch : []);
                }
                return implode('|', array_values(array_unique($types)));
            }
        }

        $type = $spec['type'] ?? null;
        if (is_array($type)) {
            $names = [];
            foreach ($type as $one) {
                $names[] = self::type(['type' => $one] + $spec);
            }
            return implode('|', array_values(array_unique($names)));
        }

        switch ($type) {
            case 'integer':
                return 'int';
            case 'boolean':
                return 'bool';
            case 'number':
                return 'number';
            case 'string':
                return 'string';
            case 'null':
                return 'null';
            case 'object':
                return '{...}';
            case 'array':
                $items = isset($spec['items']) && is_array($spec['items']) ? $spec['items'] : [];
                $inner = self::type($items);
                return (str_contains($inner, '|') ? '(' . $inner . ')' : $inner) . '[]';
        }

        return isset($spec['properties']) ? '{...}' : 'any';
    }

    /** @param array<mixed> $spec */
    private static function enum(array $spec): string
    {
        if (! isset($spec['enum']) || ! is_array($spec['enum']) || [] === $spec['enum']) {
            return '';
        }
        $values = array_map([self::class, 'json'], array_values($spec['enum']));
        if (count($values) > self::MAX_ENUM) {
            $values   = array_slice($values, 0, self::MAX_ENUM - 1);
            $values[] = '...';
        }

        return implode('|', $values);
    }

    /**
     * @param list<array{name: string, required: bool, type: string, enum: string, default: string}> $args
     */
    private static function render(string $name, array $args, bool $enums, bool $defaults, int $keep): string
    {
        $parts = [];
        foreach (array_slice($args, 0, $keep) as $arg) {
            $type = $enums && '' !== $arg['enum'] ? $arg['enum'] : $arg['type'];
            $part = $arg['name'] . ($arg['required'] ? '' : '?') . ': ' . $type;
            if ($defaults && '' !== $arg['default']) {
                $part .= ' = ' . $arg['default'];
            }
            $parts[] = $part;
        }
        if ($keep < count($args)) {
            $parts[] = '...';
        }

        return $name . '(' . implode(', ', $parts) . ')';
    }

    private static function json(mixed $value): string
    {
        $json = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return false === $json ? 'null' : $json;
    }
}
