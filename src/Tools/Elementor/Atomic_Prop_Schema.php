<?php

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads Elementor's OWN atomic prop metadata for an element type (issue #137).
 *
 * Every Elementor 4.x atomic element declares a props schema
 * (`static::get_props_schema()`), and each entry is a Prop_Type object that
 * already knows three things we would otherwise have to hand-maintain:
 *
 *   - its `$$type` key            Prop_Type::get_key()      -> 'string', 'html-v3', 'link', ...
 *   - the aliases agents guess    meta['aliases']           -> e-heading 'title' accepts text/content/heading
 *   - the allowed enum values     get_settings()['enum']    -> heading tag (h1..h6 on 4.3, plus span on 4.4)
 *
 * Reading that metadata instead of keeping a private alias table is the whole
 * point: when Elementor renames a prop, adds an alias, or widens an enum, we
 * follow automatically and cannot drift. A hand-kept mapping table silently
 * rots the day the builder ships a new widget.
 *
 * The lookup is cached per element type for the request, and `set_for_tests()`
 * injects recorded fixtures so the mapper is testable against pinned Elementor
 * shapes even where the live atomic module is absent.
 *
 * "No metadata" and "metadata we failed to read" are kept apart (issue #257):
 * a type that is not atomic, or a site without Elementor 4, simply has no
 * schema, but an element that IS registered and whose schema throws or comes
 * back malformed is a lookup failure. `failure()` reports it so the writers
 * can refuse instead of writing unvalidated props.
 * @api pro
 */
class Atomic_Prop_Schema
{
    /** @var array<string, array<string, array{kind: string, aliases: array<int,string>, enum: ?array<int,string>, accepts: array<int,string>, default: ?array<string,mixed>}>> */
    private static array $cache = [];

    /** @var array<string, array|\Throwable>|null Recorded schemas that stand in for the live registry. */
    private static ?array $recorded = null;

    /** @var array<string, string> Element type => why its schema could not be read. */
    private static array $failures = [];

    /**
     * Test seam: use recorded prop metadata instead of the live Elementor
     * registry. Pass null to go back to reading the real thing. A Throwable
     * in place of a type's schema stands for a schema that threw on read.
     *
     * @param array<string, array<string, array>|\Throwable>|null $schemas
     * @api pro
     */
    public static function set_for_tests(?array $schemas): void
    {
        self::$recorded = $schemas;
        self::$cache    = [];
        self::$failures = [];
    }

    /** @api pro */
    public static function flush(): void
    {
        self::$cache    = [];
        self::$failures = [];
    }

    /**
     * Why this element type's schema could not be read, or null when it was
     * read (or legitimately does not exist: not atomic, no Elementor 4).
     * @api pro
     */
    public static function failure(string $element_type): ?string
    {
        self::for_type($element_type);

        return self::$failures[ $element_type ] ?? null;
    }

    /**
     * Whether we have prop metadata for this element type at all.
     *
     * @api pro
     */
    public static function known(string $element_type): bool
    {
        return [] !== self::for_type($element_type);
    }

    /**
     * @return array<string, array{kind: string, aliases: array<int,string>, enum: ?array<int,string>, accepts: array<int,string>, default: ?array<string,mixed>}>
     *         Prop name => metadata. Empty when the type is unknown here
     *         (not an atomic element, or Elementor is not loaded).
     * @api pro
     */
    public static function for_type(string $element_type): array
    {
        if (isset(self::$cache[ $element_type ])) {
            return self::$cache[ $element_type ];
        }

        if (null !== self::$recorded) {
            $recorded = self::$recorded[ $element_type ] ?? [];
            if ($recorded instanceof \Throwable) {
                self::$failures[ $element_type ] = self::failure_message($element_type, $recorded->getMessage());
                $recorded = [];
            }
            $schema = self::normalize_recorded($recorded);
        } else {
            $schema = self::read_live($element_type);
        }

        return self::$cache[ $element_type ] = $schema;
    }

    /**
     * Resolve a caller-supplied prop name to the real prop name, using
     * Elementor's declared aliases. Returns null when the schema is known and
     * the name is not (so the caller can warn rather than write a prop the
     * element will ignore).
     * @api pro
     */
    public static function canonical(string $element_type, string $name): ?string
    {
        $schema = self::for_type($element_type);

        if ([] === $schema || isset($schema[ $name ])) {
            return '' === $name ? null : $name;
        }

        foreach ($schema as $prop => $meta) {
            if (in_array($name, $meta['aliases'], true)) {
                return $prop;
            }
        }

        return null;
    }

    /**
     * The `$$type` key Elementor expects for a prop, or null when unknown.
     *
     * @api pro
     */
    public static function kind(string $element_type, string $prop): ?string
    {
        $schema = self::for_type($element_type);

        return isset($schema[ $prop ]) ? $schema[ $prop ]['kind'] : null;
    }

    /**
     * @return array<int,string>|null Allowed string values for a prop, when Elementor declares an enum.
     *
     * @api pro
     */
    public static function enum(string $element_type, string $prop): ?array
    {
        $schema = self::for_type($element_type);

        return isset($schema[ $prop ]) ? $schema[ $prop ]['enum'] : null;
    }

    /**
     * Whether a `$$type` is one Elementor will accept for this prop. A prop
     * wrapped in a union accepts several (its own type plus the dynamic-tag
     * and component-override alternates), and none of those need repairing.
     * @api pro
     */
    public static function accepts(string $element_type, string $prop, string $kind): bool
    {
        $schema = self::for_type($element_type);

        if (! isset($schema[ $prop ])) {
            return false;
        }

        return in_array($kind, $schema[ $prop ]['accepts'], true);
    }

    /**
     * Pull the schema off the live element class. Everything is guarded:
     * Elementor may be absent, pre-4.0, or the type may simply not be atomic,
     * and all of those mean "no metadata", never a fatal.
     *
     * @return array<string, array{kind: string, aliases: array<int,string>, enum: ?array<int,string>, accepts: array<int,string>, default: ?array<string,mixed>}>
     */
    private static function read_live(string $element_type): array
    {
        // A registered element without a props schema is a classic (v3)
        // widget: no atomic metadata, and nothing failed. A registry that
        // threw is recorded as a failure by resolve_element().
        $element = self::resolve_element($element_type);
        if (null === $element || ! method_exists($element, 'get_props_schema')) {
            return [];
        }

        try {
            $props = $element::get_props_schema();
        } catch (\Throwable $e) {
            self::$failures[ $element_type ] = self::failure_message($element_type, $e->getMessage());

            return [];
        }

        if (! is_array($props)) {
            self::$failures[ $element_type ] = self::failure_message($element_type, 'get_props_schema() returned ' . gettype($props) . ', not an array');

            return [];
        }

        $schema = [];
        foreach ($props as $name => $prop_type) {
            if (! is_object($prop_type) || ! method_exists($prop_type, 'get_key')) {
                continue;
            }

            $aliases = self::aliases_of($prop_type);
            $primary = self::primary_of($prop_type);

            $schema[ (string) $name ] = [
                'kind'    => (string) $primary::get_key(),
                'aliases' => $aliases,
                'enum'    => self::enum_of($primary),
                'accepts' => self::accepted_kinds($prop_type),
                'default' => self::default_of($primary) ?? self::default_of($prop_type),
            ];
        }

        return $schema;
    }

    private static function failure_message(string $element_type, string $reason): string
    {
        return sprintf(
            'Could not read the props schema Elementor declares for %s (%s), so its props cannot be validated. Nothing was written; retry, and check that Elementor and its add-ons are up to date.',
            $element_type,
            '' !== $reason ? $reason : 'no reason given'
        );
    }

    /**
     * Elementor wraps most props in a Union_Prop_Type at runtime (the
     * components and dynamic-tags modules both extend the schema through the
     * `elementor/atomic-widgets/props-schema` filter), with the element's own
     * declared type first and the alternates after it. The union's declared
     * type is the one to build for; the alternates are still valid to store,
     * which is what `accepts` records.
     */
    private static function primary_of(object $prop_type): object
    {
        if ('union' !== (string) $prop_type::get_key() || ! method_exists($prop_type, 'get_prop_types')) {
            return $prop_type;
        }

        $members = $prop_type->get_prop_types();
        $first   = is_array($members) ? reset($members) : false;

        return is_object($first) && method_exists($first, 'get_key') ? $first : $prop_type;
    }

    /** @return array<int,string> every `$$type` this prop legitimately accepts. */
    private static function accepted_kinds(object $prop_type): array
    {
        if ('union' !== (string) $prop_type::get_key() || ! method_exists($prop_type, 'get_prop_types')) {
            return [(string) $prop_type::get_key()];
        }

        $members = $prop_type->get_prop_types();

        return is_array($members) && [] !== $members
            ? array_values(array_map('strval', array_keys($members)))
            : ['union'];
    }

    /**
     * @return object|null The registered widget or element instance for a
     *                     type. A registry that throws is a lookup failure,
     *                     recorded for failure(), not an unknown type.
     */
    private static function resolve_element(string $element_type): ?object
    {
        if ('' === $element_type || ! class_exists('\\Elementor\\Plugin')) {
            return null;
        }

        try {
            $plugin = \Elementor\Plugin::instance();

            if (isset($plugin->widgets_manager)) {
                $widget = $plugin->widgets_manager->get_widget_types($element_type);
                if (is_object($widget)) {
                    return $widget;
                }
            }

            if (isset($plugin->elements_manager)) {
                $element = $plugin->elements_manager->get_element_types($element_type);
                if (is_object($element)) {
                    return $element;
                }
            }
        } catch (\Throwable $e) {
            self::$failures[ $element_type ] = self::failure_message($element_type, $e->getMessage());

            return null;
        }

        return null;
    }

    /** @return array<int,string> */
    private static function aliases_of(object $prop_type): array
    {
        if (! method_exists($prop_type, 'get_meta')) {
            return [];
        }

        $meta    = (array) $prop_type->get_meta();
        $aliases = $meta['aliases'] ?? [];

        if (! is_array($aliases)) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $aliases), static fn ($alias) => '' !== $alias));
    }

    /** @return array<string,mixed>|null The prop's default in stored `$$type` form, when Elementor declares one. */
    private static function default_of(object $prop_type): ?array
    {
        if (! method_exists($prop_type, 'get_default')) {
            return null;
        }

        try {
            $default = $prop_type->get_default();
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_array($default) || [] === $default) {
            return null;
        }

        $out = [];
        foreach ($default as $key => $value) {
            $out[ (string) $key ] = $value;
        }

        return $out;
    }

    /** @return array<int,string>|null */
    private static function enum_of(object $prop_type): ?array
    {
        $enum = null;

        if (method_exists($prop_type, 'get_enum')) {
            $enum = $prop_type->get_enum();
        } elseif (method_exists($prop_type, 'get_setting')) {
            $enum = $prop_type->get_setting('enum');
        }

        if (! is_array($enum) || [] === $enum) {
            return null;
        }

        return array_values(array_map('strval', $enum));
    }

    /**
     * Recorded fixtures are written in the same shape the live reader emits,
     * with aliases/enum optional.
     *
     * @return array<string, array{kind: string, aliases: array<int,string>, enum: ?array<int,string>, accepts: array<int,string>, default: ?array<string,mixed>}>
     */
    private static function normalize_recorded(array $recorded): array
    {
        $schema = [];

        foreach ($recorded as $name => $meta) {
            if (! is_array($meta) || ! isset($meta['kind'])) {
                continue;
            }

            $kind = (string) $meta['kind'];

            $schema[ (string) $name ] = [
                'kind'    => $kind,
                'aliases' => array_values(array_map('strval', (array) ($meta['aliases'] ?? []))),
                'enum'    => isset($meta['enum']) && is_array($meta['enum']) && [] !== $meta['enum']
                    ? array_values(array_map('strval', $meta['enum']))
                    : null,
                'accepts' => isset($meta['accepts']) && is_array($meta['accepts']) && [] !== $meta['accepts']
                    ? array_values(array_map('strval', $meta['accepts']))
                    : [$kind],
                'default' => isset($meta['default']) && is_array($meta['default']) ? $meta['default'] : null,
            ];
        }

        return $schema;
    }
}
