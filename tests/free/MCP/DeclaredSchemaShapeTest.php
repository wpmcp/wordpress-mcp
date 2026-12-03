<?php

declare(strict_types=1);

namespace WPMCP\Tests\Free\MCP;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Output_Schemas;
use WPMCP\Plugin;

/**
 * Every schema WPMCP declares is written so that it reaches the wire as a
 * JSON object, whichever adapter serializes it (issues #586, #591).
 *
 * Wire_Schema converts the empty PHP arrays of a schema on the routes WPMCP
 * answers itself. The released MCP Adapter plugin (0.7.0 and later) answers
 * a 2026-07-28 tools/list on its own: it drops an empty top-level
 * `properties` and otherwise sends the input schema as written, so a nested
 * empty array, such as `'value' => []` for an argument of any type, goes
 * out as the JSON list `[]`. JSON Schema needs an object (or a boolean)
 * there, and clients that validate tool schemas drop the tool.
 *
 * So below the root `properties`, no schema and no map of schemas may be an
 * empty array: an "any value" schema carries at least a description. This
 * covers every declared ability and every one held back for an inactive
 * plugin, not only the ones a test site happens to list.
 */
final class DeclaredSchemaShapeTest extends \WP_UnitTestCase
{
    /** Keywords whose value maps names to schemas. */
    private const SCHEMA_MAPS = [ 'properties', 'patternProperties', 'definitions', '$defs', 'dependentSchemas' ];

    /** Keywords whose value is one schema. */
    private const SCHEMA_SINGLES = [
        'items', 'additionalProperties', 'additionalItems', 'not', 'if', 'then', 'else',
        'contains', 'propertyNames', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema',
    ];

    /** Keywords whose value is a list of schemas. */
    private const SCHEMA_LISTS = [ 'allOf', 'anyOf', 'oneOf', 'prefixItems' ];

    public static function wpSetUpBeforeClass(): void
    {
        if (0 === did_action('wp_abilities_api_init')) {
            do_action('wp_abilities_api_init');
        }
    }

    /** @return array<string, Ability> */
    private function abilities(): array
    {
        $registrar = Plugin::instance()->registrar();
        $all       = [];
        foreach ($registrar->declared() as $ability) {
            $all[ $ability->name ] = $ability;
        }
        foreach ($registrar->held() as $name => $entry) {
            $all[ $name ] = $entry['ability'];
        }

        return $all;
    }

    /**
     * @param mixed         $node
     * @param list<string>  $errors
     */
    private function sweep($node, string $path, array &$errors, bool $root = false): void
    {
        if (! is_array($node)) {
            return;
        }
        if ([] === $node && ! $root) {
            $errors[] = $path . ' is an empty array';
            return;
        }
        foreach (self::SCHEMA_MAPS as $keyword) {
            if (! isset($node[ $keyword ]) || ! is_array($node[ $keyword ])) {
                continue;
            }
            if ([] === $node[ $keyword ]) {
                // The adapter drops an empty top-level properties map and
                // Wire_Schema turns it into {}; anywhere deeper it is a list.
                if (! ($root && 'properties' === $keyword)) {
                    $errors[] = $path . '.' . $keyword . ' is an empty array';
                }
                continue;
            }
            foreach ($node[ $keyword ] as $member => $child) {
                $this->sweep($child, $path . '.' . $keyword . '.' . $member, $errors);
            }
        }
        foreach (self::SCHEMA_SINGLES as $keyword) {
            if (array_key_exists($keyword, $node) && is_array($node[ $keyword ])) {
                $this->sweep($node[ $keyword ], $path . '.' . $keyword, $errors);
            }
        }
        foreach (self::SCHEMA_LISTS as $keyword) {
            if (isset($node[ $keyword ]) && is_array($node[ $keyword ])) {
                foreach ($node[ $keyword ] as $i => $child) {
                    $this->sweep($child, $path . '.' . $keyword . '[' . $i . ']', $errors);
                }
            }
        }
    }

    public function test_no_declared_schema_holds_an_empty_array_where_a_schema_belongs(): void
    {
        $abilities = $this->abilities();
        $this->assertGreaterThan(100, count($abilities));

        $errors = [];
        foreach ($abilities as $name => $ability) {
            $this->sweep($ability->input_schema, $name . '.input_schema', $errors, true);
            $this->sweep(Output_Schemas::for_ability($name), $name . '.output_schema', $errors, true);
        }

        $this->assertSame([], $errors, "Schemas that would reach the wire as a JSON list:\n" . implode("\n", $errors));
    }

    public function test_set_term_meta_value_accepts_any_type_and_reaches_the_wire_as_an_object(): void
    {
        $abilities = $this->abilities();
        $this->assertArrayHasKey('wpmcp/set-term-meta', $abilities);

        $value = $abilities['wpmcp/set-term-meta']->input_schema['properties']['value'] ?? null;
        $this->assertIsArray($value);
        $this->assertArrayNotHasKey('type', $value, 'value takes any JSON type; null deletes the key.');
        $this->assertStringStartsWith('{', (string) wp_json_encode($value));
    }
}
