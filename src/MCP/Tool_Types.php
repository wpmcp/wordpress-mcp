<?php

declare(strict_types=1);

namespace WPMCP\MCP;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * TypeScript declarations for tools (wordpress-mcp#1136, #1719).
 *
 * Clients that let a model write code against tools (code mode,
 * programmatic tool calling) do best with precise types. This turns each
 * tool's input schema and output schema into `.d.ts` text: one input and
 * one output interface and one function per tool, with the descriptions as
 * doc comments. It reads only the schemas it is handed, so the same text
 * comes out for the same contracts.
 *
 * The mapping covers the JSON Schema the tools use: type (one or a list),
 * enum, const, properties with required, items, additionalProperties,
 * anyOf and oneOf. Anything it cannot express becomes `unknown`, never a
 * narrower type than the schema allows. Output interfaces stay open (an
 * index signature), because a result may carry fields its schema does not
 * list; input interfaces are open only when the schema says so.
 */
final class Tool_Types
{
    /** Nesting deeper than this is typed `unknown`. */
    private const MAX_DEPTH = 8;

    /** Words a function name cannot be in a declaration file. */
    private const RESERVED = [
        'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete', 'do', 'else',
        'enum', 'export', 'extends', 'false', 'finally', 'for', 'function', 'if', 'import', 'in', 'instanceof',
        'new', 'null', 'return', 'super', 'switch', 'this', 'throw', 'true', 'try', 'typeof', 'var', 'void',
        'while', 'with', 'implements', 'interface', 'let', 'package', 'private', 'protected', 'public',
        'static', 'yield', 'await',
    ];

    /**
     * Declarations for registered abilities: the wire input schema and the
     * output schema each one is listed with.
     *
     * @param list<Ability> $abilities
     */
    public static function for_abilities(array $abilities): string
    {
        $tools   = [];
        $catalog = Output_Schemas::catalog();
        foreach ($abilities as $ability) {
            $tools[] = [
                'name'          => $ability->name,
                'description'   => $ability->description,
                'input_schema'  => Wire_Schema::input($ability->input_schema),
                'output_schema' => $catalog[ $ability->name ] ?? Output_Schemas::OBJECT,
            ];
        }

        return self::declarations($tools);
    }

    /**
     * Declarations for tool contracts.
     *
     * @param list<array{name:string, description?:string, input_schema?:mixed, output_schema?:mixed}> $tools
     */
    public static function declarations(array $tools): string
    {
        $out  = "// WP MCP tool types, generated from the tools' input and output schemas.\n";
        $used = [];
        foreach ($tools as $tool) {
            $name = $tool['name'];
            $base = self::unique(self::pascal($name), $used);
            $fn   = lcfirst($base);
            if (in_array($fn, self::RESERVED, true)) {
                $fn .= 'Tool';
            }

            $out .= "\n";
            $out .= 'export interface ' . $base . 'Input ' . self::object_body(self::as_schema($tool['input_schema'] ?? null), 0, false) . "\n";
            $out .= 'export interface ' . $base . 'Output ' . self::object_body(self::as_schema($tool['output_schema'] ?? null), 0, true) . "\n";
            $doc  = trim($tool['description'] ?? '');
            $out .= self::doc(('' === $doc ? '' : $doc . "\n") . 'Tool: ' . $name, '');
            $out .= 'export declare function ' . $fn . '(input: ' . $base . 'Input): Promise<' . $base . "Output>;\n";
        }

        return $out;
    }

    /** A TypeScript type for one schema. */
    public static function type(mixed $schema, int $depth = 0, bool $open = true): string
    {
        $schema = self::as_schema($schema);
        if ($depth > self::MAX_DEPTH || [] === $schema) {
            return 'unknown';
        }

        if (array_key_exists('const', $schema)) {
            return self::literal($schema['const']);
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && [] !== $schema['enum']) {
            return implode(' | ', array_map([ self::class, 'literal' ], array_values($schema['enum'])));
        }
        foreach ([ 'anyOf', 'oneOf' ] as $keyword) {
            if (isset($schema[ $keyword ]) && is_array($schema[ $keyword ]) && [] !== $schema[ $keyword ]) {
                $parts = [];
                foreach ($schema[ $keyword ] as $branch) {
                    $parts[] = self::type($branch, $depth + 1, $open);
                }
                return self::union($parts);
            }
        }

        $types = $schema['type'] ?? null;
        if (null === $types) {
            $types = isset($schema['properties']) ? 'object' : (isset($schema['items']) ? 'array' : null);
        }
        if (null === $types) {
            return 'unknown';
        }

        $parts = [];
        foreach ((array) $types as $one) {
            $parts[] = self::single(is_string($one) ? $one : '', $schema, $depth, $open);
        }

        return self::union($parts);
    }

    /**
     * @param array<string,mixed> $schema
     */
    private static function single(string $type, array $schema, int $depth, bool $open): string
    {
        switch ($type) {
            case 'string':
                return 'string';
            case 'integer':
            case 'number':
                return 'number';
            case 'boolean':
                return 'boolean';
            case 'null':
                return 'null';
            case 'array':
                $items = $schema['items'] ?? null;
                if (is_array($items) && [] !== $items && array_is_list($items)) {
                    return 'unknown[]';
                }
                // Same depth: an array adds no indentation level.
                $item = null === $items ? 'unknown' : self::type($items, $depth, $open);
                return (! str_starts_with($item, '{') && str_contains($item, ' | ') ? '(' . $item . ')' : $item) . '[]';
            case 'object':
                return self::object_body($schema, $depth, $open);
            default:
                return 'unknown';
        }
    }

    /**
     * The `{ ... }` body of an object schema.
     *
     * @param array<string,mixed> $schema
     */
    private static function object_body(array $schema, int $depth, bool $open): string
    {
        $properties = self::as_schema($schema['properties'] ?? null);
        $required   = is_array($schema['required'] ?? null) ? array_map(static fn (mixed $key): string => is_scalar($key) ? (string) $key : '', $schema['required']) : [];
        $extra      = $schema['additionalProperties'] ?? null;
        $indent     = str_repeat('  ', $depth + 1);

        $lines = [];
        foreach ($properties as $key => $property) {
            // A numeric property name comes back from PHP as an int key.
            $key         = sprintf('%s', $key);
            $property    = self::as_schema($property);
            $description = isset($property['description']) && is_string($property['description']) ? $property['description'] : '';
            if ('' !== trim($description)) {
                $lines[] = rtrim(self::doc($description, $indent));
            }
            $lines[] = $indent . self::key($key) . (in_array($key, $required, true) ? '' : '?') . ': ' . self::type($property, $depth + 1, $open) . ';';
        }
        // Required members the schema names but does not describe.
        foreach ($required as $key) {
            if (! array_key_exists($key, $properties)) {
                $lines[] = $indent . self::key($key) . ': unknown;';
            }
        }

        if (is_array($extra) || $extra instanceof \stdClass) {
            $value = [] === self::as_schema($extra) ? 'unknown' : self::type($extra, $depth + 1, $open);
            $lines[] = $indent . '[key: string]: ' . ($properties === [] ? $value : 'unknown') . ';';
        } elseif (true === $extra || ($open && false !== $extra) || ([] === $properties && false !== $extra)) {
            $lines[] = $indent . '[key: string]: unknown;';
        }

        if ([] === $lines) {
            return '{}';
        }

        return "{\n" . implode("\n", $lines) . "\n" . str_repeat('  ', $depth) . '}';
    }

    /** A doc comment, closed safely. */
    private static function doc(string $text, string $indent): string
    {
        $text  = str_replace('*/', '*\/', $text);
        $split = preg_split('/\r\n|\r|\n/', trim($text));
        $lines = false === $split ? [] : $split;
        if (1 === count($lines)) {
            return $indent . '/** ' . $lines[0] . " */\n";
        }
        $out = $indent . "/**\n";
        foreach ($lines as $line) {
            $out .= rtrim($indent . ' * ' . $line) . "\n";
        }

        return $out . $indent . " */\n";
    }

    private static function literal(mixed $value): string
    {
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || null === $value) {
            return (string) wp_json_encode($value);
        }

        return 'unknown';
    }

    /** @param list<string> $parts */
    private static function union(array $parts): string
    {
        $parts = array_values(array_unique($parts));
        if (in_array('unknown', $parts, true)) {
            return 'unknown';
        }

        return implode(' | ', $parts);
    }

    private static function key(string $key): string
    {
        return 1 === preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $key) ? $key : (string) wp_json_encode($key);
    }

    /** wpmcp/list-posts => ListPosts. */
    private static function pascal(string $name): string
    {
        $short = false !== strpos($name, '/') ? substr($name, (int) strrpos($name, '/') + 1) : $name;
        $split = preg_split('/[^A-Za-z0-9]+/', $short);
        $words = false === $split ? [] : $split;
        $out   = implode('', array_map(static fn (string $word): string => ucfirst(strtolower($word)), $words));
        if ('' === $out) {
            $out = 'Tool';
        }

        return ctype_digit($out[0]) ? 'Tool' . $out : $out;
    }

    /** @param array<string,true> $used */
    private static function unique(string $base, array &$used): string
    {
        $name = $base;
        for ($n = 2; isset($used[ $name ]); $n++) {
            $name = $base . $n;
        }
        $used[ $name ] = true;

        return $name;
    }

    /** @return array<string,mixed> */
    private static function as_schema(mixed $schema): array
    {
        if ($schema instanceof \stdClass) {
            $schema = json_decode((string) wp_json_encode($schema), true);
        }

        if (! is_array($schema)) {
            return [];
        }
        $out = [];
        foreach ($schema as $key => $value) {
            $out[ (string) $key ] = $value;
        }

        return $out;
    }
}
