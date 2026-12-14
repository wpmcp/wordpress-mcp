<?php

declare(strict_types=1);

namespace WPMCP\Tools\Builders;

use WPMCP\Safety\Code_Fields;
use WPMCP\Safety\Code_Values;
use WPMCP\Safety\Decoded_Tree;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where a Bricks layout keeps code, recorded from Bricks 2.3.9: what its
 * own save (Helpers::security_check_elements_before_save()) leaves to users
 * allowed to run code, and the function calls interactions make.
 *
 * - A code element set to run (settings.executeCode): the PHP and HTML it
 *   evaluates (code), the CSS and JavaScript it prints in style and script
 *   tags (cssCode, javascriptCode) and the dynamic data it may use instead
 *   (useDynamicData). A code element that only shows its code prints it
 *   escaped, as text.
 * - A query editor (settings.query.queryEditor), PHP Bricks runs while
 *   useQueryEditor is on.
 * - {echo:...} dynamic data tags, which call PHP functions, in any value.
 * - Interactions with the javascript action: the global function they call
 *   and the arguments they pass it.
 * - Custom CSS (_cssCustom and its breakpoint, state and variant keys).
 * - Any other setting at a breakpoint whose value holds "{": Bricks prints
 *   it as plain CSS when its control has no css rules, and an unknown key
 *   has none (Assets::generate_css_rules_from_setting()).
 * - Custom attributes (settings._attributes): each name and value is
 *   printed on the element as an attribute, so they are judged as markup.
 * - Style values (wpmcp-pro#934): Bricks prints a string setting of a
 *   control with css rules inside the element's or class's rule as
 *   "property: value" (Assets::generate_css_rules_from_setting(), "Simple
 *   string CSS value", and the typography, border, box-shadow and
 *   background cases for nested values), so every string under such a
 *   setting is judged with Code_Values::css_value(), leaf by leaf. The
 *   controls come from Bricks' element registry (Elements::get_element()):
 *   an element's own controls, or every element's for a global class
 *   (Assets::generate_global_classes() uses the controls of each element
 *   the class is on). When a setting's control cannot be read, an
 *   underscore key is a style control (Bricks' shared style controls,
 *   _width, _margin, _typography), except the ones listed in NOT_STYLE.
 *   Content settings (text, links, dynamic tags such as {post_title}) are
 *   not style values. A background image that is one dynamic tag
 *   (_background.image.useDynamicData) stays editable: Bricks renders it as
 *   an image and prints it through esc_url_raw() in quotes
 *   (Assets::generate_css_url_value()).
 * - Selectors (wpmcp-pro#983): Bricks prints an element's or a class's
 *   selectors[].selector, the element's CSS id (_cssId, after rendering its
 *   dynamic data) and its id raw as the rule's selector
 *   (Assets::generate_inline_css_from_element(), generate_global_classes(),
 *   Helpers::get_element_attribute_id(), which only runs esc_attr()), so
 *   each is judged with Code_Values::css_selector().
 * - Global variables and palette colors, when the code fields read one of
 *   those design lists (wpmcp-pro#983): Bricks prints them in :root as
 *   "--name: value;" and "--bricks-color-<id>: value;"
 *   (Assets::format_variables_as_css(), generate_inline_css_color_vars(),
 *   which renders dynamic data in raw first), so a variable's name and
 *   value and a color's values are judged with Code_Values::css_value().
 *
 * Not written by WP MCP for a user without unfiltered_html, so not read
 * here: page settings (_bricks_page_settings, protected meta the generic
 * meta writers refuse) and theme styles (bricks_theme_styles, an option
 * update-option refuses with the other bricks_ options).
 * @api pro
 */
final class Bricks_Code_Fields implements Code_Fields
{
    /** The values of a running code element. */
    private const CODE_ELEMENT_KEYS = ['code', 'cssCode', 'javascriptCode', 'useDynamicData'];

    /** Bricks' own breakpoints; custom ones are in the bricks_breakpoints option. */
    private const BREAKPOINTS = ['desktop', 'tablet_portrait', 'mobile_landscape', 'mobile_portrait'];

    /**
     * Underscore settings Bricks does not print as CSS declarations (no css
     * rules in Bricks 2.3.9 elements/base.php, or read outside the
     * controls): judged elsewhere (_attributes as markup, _interactions as
     * code) or not printed in a style rule.
     */
    private const NOT_STYLE = ['_attributes', '_interactions', '_conditions', '_cssGlobalClasses', '_cssClasses', '_cssId', '_children'];

    /** The values of a palette color Bricks prints (light and dark modes, the raw value, its hex and rgb forms). */
    private const COLOR_VALUES = ['light', 'dark', 'raw', 'hex', 'rgb', 'hsl'];

    /** @var array<string, array<mixed>|null> Controls read from the Bricks registry, by element name ('' for every element). */
    private array $controls = [];

    /**
     * @param string $design_list The design list the values are, 'variables' or 'palettes'
     *                            (update-builder-content design_system), '' for elements and classes.
     *
     * @api pro
     */
    public function __construct(private readonly string $design_list = '')
    {
    }

    /**
     * @return list<string>
     *
     * @api pro
     */
    public function code(mixed $value): array
    {
        $out = $this->design_code($value);
        foreach (Decoded_Tree::nodes($value) as $node) {
            array_push($out, ...$this->element_code($node), ...$this->interaction_code($node), ...$this->style_code($node), ...$this->selector_code($node));
            // Custom CSS on an element or a global class, printed as given
            // (wpmcp-pro#439). Global class writes take these code fields too.
            // Bricks reads the breakpoint, state and variant keys
            // (_cssCustom:tablet_portrait, _cssCustom:variant-<id>, older
            // _cssCustom_<breakpoint>) as the same control and prints them
            // as plain CSS (wpmcp-pro#786).
            foreach ($node as $key => $setting) {
                if (! is_string($key)) {
                    continue;
                }
                // Any other value at a breakpoint that holds "{" Bricks prints
                // as plain CSS when its control has no css rules
                // (wpmcp-pro#876). The controls are not known here, so every
                // such value is judged as code.
                if (is_string($setting) && false !== strpos($setting, '{') && 0 !== stripos($key, '_cssCustom') && $this->at_breakpoint($key)) {
                    $out[] = Code_Values::of('bricks breakpoint plain css', $setting);
                    continue;
                }
                if (0 !== stripos($key, '_cssCustom')) {
                    continue;
                }
                foreach (Decoded_Tree::strings($setting) as $css) {
                    if ('' !== trim($css)) {
                        $out[] = Code_Values::of('bricks custom css', $css);
                    }
                }
            }
        }
        foreach (Decoded_Tree::strings($value) as $string) {
            if (false === strpos($string, '{echo:') || 0 === (int) preg_match_all('/\{echo:([^\}]+)\}/', $string, $tags)) {
                continue;
            }
            foreach ($tags[1] as $tag) {
                $out[] = Code_Values::of('bricks echo tag', $tag);
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     *
     * @api pro
     */
    public function markup(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::nodes($value) as $node) {
            $attributes = Decoded_Tree::fields($node['settings'] ?? null)['_attributes'] ?? null;
            if (! is_string($node['name'] ?? null) || ! is_array($attributes)) {
                continue;
            }
            foreach ($attributes as $attribute) {
                $attribute = Decoded_Tree::fields($attribute);
                $name      = $attribute['name'] ?? null;
                if (! is_string($name) || '' === $name) {
                    continue;
                }
                $text  = $attribute['value'] ?? '';
                $out[] = Code_Values::attribute($name, is_scalar($text) ? (string) $text : '');
            }
        }

        return $out;
    }

    /**
     * The strings an element or a global class has printed as its rule's
     * selector (wpmcp-pro#983): its id and name, its CSS id and each of its
     * selectors' selector.
     *
     * @param array<mixed> $node
     * @return list<string>
     */
    private function selector_code(array $node): array
    {
        if (! is_string($node['name'] ?? null) || ! is_array($node['settings'] ?? null)) {
            return [];
        }
        $selectors = [$node['id'] ?? null, $node['name'], $node['settings']['_cssId'] ?? null];
        foreach (Decoded_Tree::fields($node['selectors'] ?? null) as $selector) {
            $selectors[] = Decoded_Tree::fields($selector)['selector'] ?? null;
        }
        $out = [];
        foreach ($selectors as $selector) {
            $code = is_string($selector) ? Code_Values::css_selector('bricks selector', $selector) : null;
            if (null !== $code) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * A design list's variable names and values or palette color values
     * that break out of :root (wpmcp-pro#983).
     *
     * @return list<string>
     */
    private function design_code(mixed $value): array
    {
        $values = [];
        foreach (Decoded_Tree::fields($value) as $entry) {
            $entry = Decoded_Tree::fields($entry);
            if ('variables' === $this->design_list) {
                $values[] = $entry['name'] ?? null;
                $values[] = $entry['value'] ?? null;
            } elseif ('palettes' === $this->design_list) {
                foreach (Decoded_Tree::fields($entry['colors'] ?? null) as $color) {
                    $color = Decoded_Tree::fields($color);
                    foreach (self::COLOR_VALUES as $field) {
                        $values[] = $color[ $field ] ?? null;
                    }
                }
            }
        }
        $out = [];
        foreach ($values as $css) {
            $code = is_string($css) ? Code_Values::css_value('bricks design value', $css) : null;
            if (null !== $code) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * The style values of an element or a global class (and of its
     * selectors' settings) that break out of their rule (wpmcp-pro#934).
     * An element carries a parent key; a global class does not.
     *
     * @param array<mixed> $node
     * @return list<string>
     */
    private function style_code(array $node): array
    {
        if (! is_string($node['name'] ?? null) || ! is_array($node['settings'] ?? null)) {
            return [];
        }
        $controls = $this->registry_controls(array_key_exists('parent', $node) ? $node['name'] : '');
        $out      = $this->style_values($node['settings'], $controls);
        foreach (Decoded_Tree::fields($node['selectors'] ?? null) as $selector) {
            array_push($out, ...$this->style_values(Decoded_Tree::fields(Decoded_Tree::fields($selector)['settings'] ?? null), $controls));
        }

        return $out;
    }

    /**
     * @param array<mixed>      $settings
     * @param array<mixed>|null $controls The controls these settings are read with, null when unknown.
     * @return list<string>
     */
    private function style_values(array $settings, ?array $controls): array
    {
        $out = [];
        foreach ($settings as $key => $setting) {
            if (! is_string($key)) {
                continue;
            }
            $base = $this->control_key($key);
            // Custom CSS is code (above).
            if (0 === stripos($base, '_cssCustom')) {
                continue;
            }
            $control = null === $controls ? null : ($controls[ $base ] ?? null);
            if (is_array($control)) {
                $type = $control['type'] ?? '';
                // Bricks reads each repeater item's keys with the repeater's
                // fields as controls (Assets::generate_inline_css_from_repeater()).
                if ('repeater' === $type) {
                    $fields = is_array($control['fields'] ?? null) ? $control['fields'] : null;
                    foreach (Decoded_Tree::fields($setting) as $item) {
                        array_push($out, ...$this->style_values(Decoded_Tree::fields($item), $fields));
                    }
                    continue;
                }
                // An icon control without css rules gets a default one.
                if (! self::has_css($control) && 'icon' !== $type) {
                    continue;
                }
            } elseif (! str_starts_with($base, '_') || in_array($base, self::NOT_STYLE, true)) {
                continue;
            }
            array_push($out, ...$this->style_leaves($setting));
        }

        return $out;
    }

    /** @return list<string> */
    private function style_leaves(mixed $value, int|string $key = ''): array
    {
        if (is_string($value)) {
            if ('useDynamicData' === $key && 1 === preg_match('/^\{[^{}]+\}$/', $value)) {
                return [];
            }
            $code = Code_Values::css_value('bricks style value', $value);

            return null === $code ? [] : [$code];
        }
        $out = [];
        foreach (Decoded_Tree::fields($value) as $field => $item) {
            array_push($out, ...$this->style_leaves($item, $field));
        }

        return $out;
    }

    /**
     * The control a setting key belongs to, the way
     * Assets::generate_css_rules_from_setting() finds it: the part before
     * the first ":" (breakpoint, state, variant), or a key without ":" with
     * its "_<breakpoint>" and "_hover" suffixes taken out (before Bricks
     * 1.3.5).
     */
    private function control_key(string $key): string
    {
        $parts = explode(':', $key);
        $base  = $parts[0];
        if (count($parts) > 1) {
            return $base;
        }
        foreach ($this->breakpoints() as $breakpoint) {
            if (false !== strpos(substr($base, 1), '_' . $breakpoint)) {
                $base = str_replace('_' . $breakpoint, '', $base);
                break;
            }
        }

        return false !== strpos(substr($base, 1), '_hover') ? str_replace('_hover', '', $base) : $base;
    }

    /**
     * An element's controls from the Bricks registry, or every registered
     * element's for '' (a global class), null when Bricks is not loaded or
     * the element is not registered.
     *
     * @return array<mixed>|null
     */
    private function registry_controls(string $element): ?array
    {
        if (array_key_exists($element, $this->controls)) {
            return $this->controls[ $element ];
        }
        $registry = $this->registry();
        if ('' !== $element) {
            return $this->controls[ $element ] = isset($registry[ $element ]) ? $this->element_controls($element, $registry[ $element ]) : null;
        }
        $all = null;
        foreach ($registry ?? [] as $name => $entry) {
            foreach ($this->element_controls((string) $name, $entry) ?? [] as $key => $control) {
                // A key is a style control if any element prints it as CSS.
                if (! isset($all[ $key ]) || (is_array($control) && self::has_css($control))) {
                    $all[ $key ] = $control;
                }
            }
        }

        return $this->controls[''] = $all;
    }

    /** @param array<mixed> $control */
    private static function has_css(array $control): bool
    {
        return is_array($control['css'] ?? null) && [] !== $control['css'];
    }

    /** @return array<mixed>|null */
    private function registry(): ?array
    {
        if (! class_exists('Bricks\\Elements')) {
            return null;
        }
        $registry = \Bricks\Elements::$elements ?? null;

        return is_array($registry) && [] !== $registry ? $registry : null;
    }

    /**
     * An element's controls, loaded by Bricks when the registry holds only
     * its class (elements load on the wp hook, which a REST request skips).
     *
     * @return array<mixed>|null
     */
    private function element_controls(string $name, mixed $entry): ?array
    {
        $controls = is_array($entry) ? ($entry['controls'] ?? null) : null;
        if (! is_array($controls) && is_callable(['Bricks\\Elements', 'get_element'])) {
            try {
                $controls = call_user_func(['Bricks\\Elements', 'get_element'], ['name' => $name], 'controls');
            } catch (\Throwable $e) {
                $controls = null;
            }
        }

        return is_array($controls) && [] !== $controls ? $controls : null;
    }

    /**
     * A setting key Bricks reads as a breakpoint value, the way
     * Assets::generate_css_rules_from_setting() parses it: the second
     * ":" part names a breakpoint (_margin:tablet_portrait:hover), or a key
     * without ":" holds "_<breakpoint>" after its first letter (the form
     * before Bricks 1.3.5, _margin_tablet_portrait).
     */
    private function at_breakpoint(string $key): bool
    {
        $parts       = explode(':', $key);
        $breakpoints = $this->breakpoints();
        if (count($parts) > 1) {
            return in_array($parts[1], $breakpoints, true);
        }
        foreach ($breakpoints as $breakpoint) {
            if (false !== strpos(substr($key, 1), '_' . $breakpoint)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function breakpoints(): array
    {
        $keys   = self::BREAKPOINTS;
        $stored = get_option('bricks_breakpoints');
        foreach (is_array($stored) ? $stored : [] as $breakpoint) {
            if (is_array($breakpoint) && is_string($breakpoint['key'] ?? null) && '' !== $breakpoint['key']) {
                $keys[] = $breakpoint['key'];
            }
        }

        return $keys;
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private function element_code(array $node): array
    {
        $settings = $node['settings'] ?? null;
        if (! is_string($node['name'] ?? null) || ! is_array($settings)) {
            return [];
        }
        $out = [];
        if ('code' === $node['name'] && isset($settings['executeCode'])) {
            foreach (self::CODE_ELEMENT_KEYS as $key) {
                $code = $settings[ $key ] ?? null;
                if (is_string($code) && '' !== $code) {
                    $out[] = Code_Values::of("bricks code element {$key}", $code);
                }
            }
        }
        $query  = is_array($settings['query'] ?? null) ? $settings['query'] : [];
        $editor = $query['queryEditor'] ?? null;
        if (is_string($editor) && '' !== $editor) {
            $out[] = Code_Values::of(isset($query['useQueryEditor']) ? 'bricks query editor (on)' : 'bricks query editor', $editor);
        }

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private function interaction_code(array $node): array
    {
        $function = $node['jsFunction'] ?? null;
        if ('javascript' !== ($node['action'] ?? null) || ! is_string($function) || '' === $function) {
            return [];
        }
        $arguments = is_array($node['jsFunctionArgs'] ?? null) ? $node['jsFunctionArgs'] : [];

        return [Code_Values::of('bricks interaction call', (string) wp_json_encode([$function, Decoded_Tree::strings($arguments)]))];
    }
}
