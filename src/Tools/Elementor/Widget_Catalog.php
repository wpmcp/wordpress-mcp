<?php

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Curated Elementor widget catalog (issue #59): pure data served behind a
 * small, fixed set of generic tools, instead of dozens of per-widget tools.
 *
 * Each definition lives in Catalog/{type}.php and returns a plain array:
 * widget type, title, category, one-line purpose, keywords, the plugin the
 * widget needs ('elementor' for free core, 'elementor-pro' for the page
 * builder's own Pro tier), and a hand-distilled params map. A param spec is:
 *
 *  - type: string|html|number|integer|bool|choice|choices|url|ids|link|
 *          media|icons|slider|gallery|repeater (choices: a list of enum
 *          values; url: an http(s) URL or a site path starting with one
 *          slash; ids: a non-empty list of ids of existing, untrashed posts)
 *  - control: the REAL Elementor control name (defaults to the param name)
 *  - required, default, description, enum (choice), fields (repeater),
 *    responsive (accepts {name}_tablet / {name}_mobile variants, and the
 *    suffixes of other active breakpoints such as _laptop),
 *    unit (slider default unit), on/off (switcher stored values),
 *    sets (other control values written with the param, e.g. a toggle it needs),
 *    template_type (integer: the id must be a published Elementor library
 *    template of that type, e.g. loop-item),
 *    element (the value is written on the element under this key, such as
 *    a global widget's templateID, not in its settings; see element_keys())
 *
 * Drift is tested, not impossible: tests/free/Elementor/
 * WidgetCatalogDriftTest.php validates every satisfiable entry against the
 * live install (the Elementor Pro entries only on a leg with Elementor Pro) - the type must resolve to a real registered widget and every
 * curated control name (plus responsive variants and repeater fields) must
 * exist on the widget's own control stack.
 *
 * This class is the single validate/build core shared by add-widget,
 * update-widget, and generate-widget: validate() type-checks curated params
 * against the spec, build_settings() maps them onto Elementor's real control
 * value shapes ('yes'/'' switchers, {url,is_external,nofollow} links,
 * {id,url} media, {size,unit} sliders, repeater items with generated _id).
 * @api pro
 */
class Widget_Catalog
{
    /** @var array<string, array>|null */
    private static ?array $catalog = null;

    /**
     * @return array<string, array<mixed>> every definition, keyed by widget type.
     *
     * @api pro
     */
    public static function all(): array
    {
        if (null !== self::$catalog) {
            return self::$catalog;
        }

        $catalog = [];
        foreach (glob(__DIR__ . '/Catalog/*.php') ?: [] as $file) {
            $entry = require $file;
            if (is_array($entry) && isset($entry['type'])) {
                $catalog[ (string) $entry['type'] ] = $entry;
            }
        }

        return self::$catalog = $catalog;
    }

    /** @api pro */
    public static function has(string $type): bool
    {
        return isset(self::all()[ $type ]);
    }

    /** @api pro */
    public static function get(string $type): ?array
    {
        return self::all()[ $type ] ?? null;
    }

    /**
     * @return array<string, array{type:string,title:string,category:string,purpose:string,requires:string}>
     *
     * @api pro
     */
    public static function summaries(): array
    {
        $out = [];
        foreach (self::all() as $type => $entry) {
            $out[ $type ] = [
                'type'     => $entry['type'],
                'title'    => $entry['title'],
                'category' => $entry['category'],
                'purpose'  => $entry['purpose'],
                'requires' => $entry['requires'],
            ];
        }
        return $out;
    }

    /**
     * The curated schema served by get-widget-schema: the definition with
     * every param spec normalized (control name, required and responsive
     * flags always present).
     * @api pro
     */
    public static function curated_schema(string $type): ?array
    {
        $entry = self::get($type);
        if (null === $entry) {
            return null;
        }

        $params = [];
        foreach ($entry['params'] as $name => $spec) {
            $params[ $name ] = self::normalize_spec((string) $name, $spec);
        }

        return [
            'type'     => $entry['type'],
            'title'    => $entry['title'],
            'category' => $entry['category'],
            'purpose'  => $entry['purpose'],
            'keywords' => $entry['keywords'],
            'requires' => $entry['requires'],
            'params'   => $params,
        ];
    }

    private static function normalize_spec(string $name, array $spec): array
    {
        $out = [
            'type'        => $spec['type'],
            'control'     => (string) ($spec['control'] ?? $name),
            'required'    => (bool) ($spec['required'] ?? false),
            'responsive'  => (bool) ($spec['responsive'] ?? false),
            'description' => (string) ($spec['description'] ?? ''),
        ];
        if (array_key_exists('default', $spec)) {
            $out['default'] = $spec['default'];
        }
        if (isset($spec['enum'])) {
            $out['enum'] = $spec['enum'];
        }
        if (isset($spec['fields'])) {
            $fields = [];
            foreach ($spec['fields'] as $field_name => $field_spec) {
                $fields[ $field_name ] = self::normalize_spec((string) $field_name, $field_spec);
            }
            $out['fields'] = $fields;
        }
        return $out;
    }

    /**
     * The REAL installed Elementor widget for a type, or null. Free
     * Elementor registers promotion placeholders under Pro widget names
     * (Elementor\Modules\Promotions\...); those are ads, not widgets, and
     * must never be inserted into a page, so they resolve to null here.
     * @api pro
     */
    public static function installed_widget(string $type): ?\Elementor\Widget_Base
    {
        if (! class_exists('\\Elementor\\Plugin')) {
            return null;
        }

        $widget = \Elementor\Plugin::instance()->widgets_manager->get_widget_types($type);

        if (null === $widget || 0 === strpos(get_class($widget), 'Elementor\\Modules\\Promotions\\')) {
            return null;
        }

        return $widget;
    }

    /**
     * Validate curated params for a cataloged type.
     *
     * @param bool $enforce_required false when patching (update-widget):
     *                               a patch touches only what it names.
     * @return \WP_Error|null null when valid.
     * @api pro
     */
    public static function validate(string $type, array $params, bool $enforce_required = true): ?\WP_Error
    {
        $entry = self::get($type);
        if (null === $entry) {
            return new \WP_Error('not_cataloged', "Widget type '{$type}' is not in the curated catalog.");
        }

        $specs = $entry['params'];

        foreach ($params as $name => $value) {
            $resolved = self::resolve_param($specs, (string) $name);
            if (null === $resolved) {
                return new \WP_Error(
                    'unknown_param',
                    sprintf(
                        "Unknown param '%s' for widget type '%s'. Curated params: %s.%s",
                        $name,
                        $type,
                        implode(', ', array_keys(is_array($specs) ? $specs : [])),
                        self::inactive_breakpoint_hint((string) $name)
                    )
                );
            }

            $error = self::check_value($type, (string) $name, $resolved, $value);
            if (null !== $error) {
                return $error;
            }
        }

        if ($enforce_required) {
            foreach ($specs as $name => $spec) {
                if (! empty($spec['required']) && ! array_key_exists($name, $params)) {
                    return new \WP_Error(
                        'missing_required_param',
                        "Widget type '{$type}' requires param '{$name}'."
                    );
                }
            }
        }

        return null;
    }

    /**
     * The device suffixes a responsive param accepts: _tablet and _mobile,
     * plus every other active breakpoint (_laptop, _widescreen, _mobile_extra,
     * _tablet_extra) from the kit (issue #851). Longest first, so
     * _mobile_extra is tried before _mobile.
     *
     * @return list<string>
     */
    private static function responsive_suffixes(): array
    {
        $suffixes = ['_tablet', '_mobile'];
        $kit_id   = Elementor_Kit_Data::active_kit_id();
        if ($kit_id > 0) {
            foreach (Elementor_Kit_Data::active_breakpoints($kit_id) as $breakpoint) {
                $suffixes[] = '_' . $breakpoint['name'];
            }
        }
        $suffixes = array_values(array_unique($suffixes));
        usort($suffixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $suffixes;
    }

    /** A hint when $name ends in the suffix of a breakpoint the kit has not activated (issue #851). */
    private static function inactive_breakpoint_hint(string $name): string
    {
        foreach (['mobile_extra', 'tablet_extra', 'laptop', 'widescreen'] as $breakpoint) {
            if (str_ends_with($name, '_' . $breakpoint) && ! in_array('_' . $breakpoint, self::responsive_suffixes(), true)) {
                return " The {$breakpoint} breakpoint is not active on this site (Site Settings, Layout, Breakpoints).";
            }
        }
        return '';
    }

    /**
     * Resolve a caller-supplied param name to its spec, accepting
     * {name}_tablet / {name}_mobile variants of responsive params, and the
     * suffixes of the kit's other active breakpoints (issue #851).
     */
    private static function resolve_param(array $specs, string $name): ?array
    {
        if (isset($specs[ $name ])) {
            return $specs[ $name ];
        }

        foreach (self::responsive_suffixes() as $suffix) {
            if (str_ends_with($name, $suffix)) {
                $base = substr($name, 0, -strlen($suffix));
                if (isset($specs[ $base ]) && ! empty($specs[ $base ]['responsive'])) {
                    return $specs[ $base ];
                }
            }
        }

        return null;
    }

    /** @param mixed $value */
    private static function check_value(string $type, string $name, array $spec, $value): ?\WP_Error
    {
        $fail = static fn (string $expected) => new \WP_Error(
            'invalid_param',
            "Param '{$name}' of widget type '{$type}' must be {$expected}."
        );

        switch ($spec['type']) {
            case 'string':
            case 'html':
                return is_string($value) ? null : $fail('a string');

            case 'number':
                return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
                    ? null : $fail('a number');

            case 'integer':
                if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                    return $fail('an integer');
                }
                $min = $spec['min'] ?? null;
                $max = $spec['max'] ?? null;
                if (is_int($min) && is_int($max) && ( (int) $value < $min || (int) $value > $max )) {
                    return $fail("{$min} to {$max}");
                }
                $template_type = is_string($spec['template_type'] ?? null) ? $spec['template_type'] : '';
                return '' !== $template_type && ! self::is_library_template((int) $value, $template_type)
                    ? $fail("the id of a published {$template_type} template")
                    : null;

            case 'bool':
                return is_bool($value) ? null : $fail('a boolean');

            case 'choice':
                return in_array($value, $spec['enum'] ?? [], true)
                    ? null : $fail('one of: ' . implode(', ', $spec['enum'] ?? []));

            case 'choices':
                $enum    = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($spec['enum'] ?? null) ? $spec['enum'] : []);
                $allowed = 'a list of: ' . implode(', ', $enum);
                if (! is_array($value) || ! array_is_list($value)) {
                    return $fail($allowed);
                }
                foreach ($value as $item) {
                    if (! in_array($item, $enum, true)) {
                        return $fail($allowed);
                    }
                }
                return null;

            case 'ids':
                if (! is_array($value) || [] === $value || ! array_is_list($value)) {
                    return $fail('a non-empty list of post ids');
                }
                foreach ($value as $id) {
                    if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                        return $fail('a non-empty list of post ids');
                    }
                    $post = get_post((int) $id);
                    if (! $post instanceof \WP_Post || in_array($post->post_status, ['trash', 'auto-draft'], true)) {
                        return $fail('a list of existing post ids; there is no post ' . (int) $id);
                    }
                }
                return null;

            case 'url':
                return is_string($value) && self::is_url_or_path($value)
                    ? null : $fail('an http(s) URL or a site path starting with /');

            case 'link':
                return is_array($value) && is_string($value['url'] ?? null)
                    ? null : $fail('an object with a string url');

            case 'media':
                return is_array($value) && is_string($value['url'] ?? null) && '' !== $value['url']
                    ? null : $fail('an object with a non-empty url (and optional attachment id)');

            case 'icons':
                return is_array($value) && is_string($value['value'] ?? null)
                    ? null : $fail('an object with a string value (icon class) and optional library');

            case 'slider':
                if (is_int($value) || is_float($value)) {
                    return null;
                }
                return is_array($value) && is_numeric($value['size'] ?? null)
                    ? null : $fail('a number or an object with a numeric size (and optional unit)');

            case 'gallery':
                if (! is_array($value) || [] === $value) {
                    return is_array($value) ? null : $fail('an array of media objects');
                }
                foreach ($value as $item) {
                    if (! is_array($item) || ! is_string($item['url'] ?? null) || '' === $item['url']) {
                        return $fail('an array of media objects, each with a non-empty url');
                    }
                }
                return null;

            case 'repeater':
                if (! is_array($value)) {
                    return $fail('an array of items');
                }
                foreach ($value as $item) {
                    if (! is_array($item)) {
                        return $fail('an array of item objects');
                    }
                    foreach ($item as $field_name => $field_value) {
                        $field_spec = $spec['fields'][ $field_name ] ?? null;
                        if (null === $field_spec) {
                            return new \WP_Error(
                                'unknown_param',
                                sprintf(
                                    "Unknown repeater field '%s' in param '%s' of widget type '%s'. Fields: %s.",
                                    $field_name,
                                    $name,
                                    $type,
                                    implode(', ', array_keys($spec['fields'] ?? []))
                                )
                            );
                        }
                        $error = self::check_value($type, "{$name}.{$field_name}", $field_spec, $field_value);
                        if (null !== $error) {
                            return $error;
                        }
                    }
                    foreach ($spec['fields'] ?? [] as $field_name => $field_spec) {
                        if (! empty($field_spec['required']) && ! array_key_exists($field_name, $item)) {
                            return new \WP_Error(
                                'missing_required_param',
                                "Each '{$name}' item of widget type '{$type}' requires field '{$field_name}'."
                            );
                        }
                    }
                }
                return null;
        }

        return $fail('a supported value');
    }

    /** A published Elementor library template of the given type (wpmcp-pro#823). */
    private static function is_library_template(int $id, string $template_type): bool
    {
        $post = $id > 0 ? get_post($id) : null;
        return $post instanceof \WP_Post
            && 'elementor_library' === $post->post_type
            && 'publish' === $post->post_status
            && $template_type === get_post_meta($id, '_elementor_template_type', true);
    }

    /** An absolute http(s) URL, or a site path such as /thanks/ (never //host or a script scheme). */
    private static function is_url_or_path(string $value): bool
    {
        if (1 === preg_match('#^/(?!/)\S*$#', $value)) {
            return true;
        }
        $scheme = strtolower((string) wp_parse_url($value, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true)
            && false !== filter_var($value, FILTER_VALIDATE_URL)
            && '' !== (string) wp_parse_url($value, PHP_URL_HOST);
    }

    /**
     * Map validated curated params onto Elementor's real settings array.
     * Assumes validate() has already passed. $stored is the widget's current
     * settings on a patch (update-widget): a repeater item keeps the _id of
     * the stored item at the same index, so Elementor's per-item
     * .elementor-repeater-item-{_id} CSS survives the edit (wpmcp-pro#525).
     *
     * @param array<mixed> $params
     * @param array<mixed> $stored
     * @return array<mixed>
     * @api pro
     */
    public static function build_settings(string $type, array $params, array $stored = []): array
    {
        $entry = self::get($type);
        if (null === $entry) {
            return [];
        }

        $settings = [];
        foreach ($params as $name => $value) {
            $suffix = '';
            $base   = (string) $name;
            foreach (self::responsive_suffixes() as $candidate) {
                if (str_ends_with($base, $candidate) && ! isset($entry['params'][ $base ])) {
                    $suffix = $candidate;
                    $base   = substr($base, 0, -strlen($candidate));
                    break;
                }
            }

            $spec = $entry['params'][ $base ] ?? null;
            if (! is_array($spec) || isset($spec['element'])) {
                continue;
            }

            $control = (string) ($spec['control'] ?? $base) . $suffix;

            $settings[ $control ] = self::build_value($spec, $value, $stored[ $control ] ?? null);

            foreach ((array) ($spec['sets'] ?? []) as $other => $other_value) {
                $settings[ (string) $other ] ??= $other_value;
            }
        }

        return $settings;
    }

    /**
     * Validated params that belong on the element itself rather than in its
     * settings (spec key `element`), such as a global widget instance's
     * templateID (wpmcp-pro#839), keyed by that element key.
     *
     * @param array<mixed> $params
     * @return array<string, mixed>
     * @api pro
     */
    public static function element_keys(string $type, array $params): array
    {
        $out   = [];
        $specs = self::get($type)['params'] ?? [];
        foreach (is_array($specs) ? $specs : [] as $name => $spec) {
            if (is_array($spec) && is_string($spec['element'] ?? null) && array_key_exists((string) $name, $params)) {
                $out[ $spec['element'] ] = self::build_value($spec, $params[ (string) $name ]);
            }
        }
        return $out;
    }

    /**
     * The _id of a stored repeater item when it is a usable Elementor id.
     *
     */
    private static function stored_item_id(mixed $item): ?string
    {
        $id = is_array($item) ? ($item['_id'] ?? null) : null;
        return is_string($id) && 1 === preg_match('/^[A-Za-z0-9]{1,32}$/', $id) ? $id : null;
    }

    /**
     * @param array<mixed> $spec
     * @param mixed        $stored The control's current value on a patch, else null.
     */
    private static function build_value(array $spec, mixed $value, mixed $stored = null): mixed
    {
        switch ($spec['type']) {
            case 'bool':
                return $value ? (string) ($spec['on'] ?? 'yes') : (string) ($spec['off'] ?? '');

            case 'link':
                return [
                    'url'         => (string) $value['url'],
                    'is_external' => ! empty($value['is_external']) ? 'on' : '',
                    'nofollow'    => ! empty($value['nofollow']) ? 'on' : '',
                ];

            case 'media':
                return [
                    'id'  => (int) ($value['id'] ?? 0),
                    'url' => (string) $value['url'],
                ];

            case 'icons':
                return [
                    'value'   => (string) $value['value'],
                    'library' => (string) ($value['library'] ?? ''),
                ];

            case 'slider':
                $size = is_array($value) ? $value['size'] : $value;
                $unit = is_array($value) && isset($value['unit'])
                    ? (string) $value['unit']
                    : (string) ($spec['unit'] ?? 'px');
                return ['unit' => $unit, 'size' => (float) $size, 'sizes' => []];

            case 'gallery':
                $items = [];
                foreach ($value as $item) {
                    $items[] = [
                        'id'  => (int) ($item['id'] ?? 0),
                        'url' => (string) $item['url'],
                    ];
                }
                return $items;

            case 'repeater':
                $items = [];
                $prior = is_array($stored) ? array_values($stored) : [];
                foreach (is_array($value) ? array_values($value) : [] as $index => $item) {
                    $built = ['_id' => self::stored_item_id($prior[ $index ] ?? null) ?? Element_Id::generate()];
                    foreach ($item as $field_name => $field_value) {
                        $field_spec = $spec['fields'][ $field_name ] ?? null;
                        if (null === $field_spec) {
                            continue;
                        }
                        $field_control           = (string) ($field_spec['control'] ?? $field_name);
                        $built[ $field_control ] = self::build_value($field_spec, $field_value);
                    }
                    $items[] = $built;
                }
                return $items;

            case 'number':
                return is_string($value) ? (float) $value + 0 : $value;

            case 'integer':
                return (int) $value;

            case 'choices':
                return is_array($value) ? array_values($value) : [];

            case 'ids':
                return is_array($value) ? array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, array_values($value)) : [];

            default:
                return $value;
        }
    }
}
