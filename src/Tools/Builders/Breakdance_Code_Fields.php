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
 * Where a document on the Breakdance engine (Breakdance, and Oxygen 6 under
 * its own element set) keeps code, recorded from the Oxygen 6.1 source,
 * which ships the engine. Its save stores the tree as sent and its renderer
 * prints element properties raw, so:
 *
 * - code elements (PHP Code, JavaScript Code, CSS Code, HTML Code, and
 *   Breakdance's Code Block): every property value, since the element runs
 *   or prints what it holds;
 * - PHP the engine evaluates from a property: a loop's PHP query
 *   (query.php, with whether it is active), a term query (term_query),
 *   a custom PHP display condition (ruleSlug custom-php), and dynamic data
 *   shortcodes that return PHP or process a value ([breakdance_dynamic ...
 *   phpreturn, process_value or code]) in any value;
 * - interactions that call a JavaScript function or set an attribute
 *   (javascript_function, set_attribute);
 * - custom CSS: settings.advanced.css on any element and a selector's
 *   custom_css, printed as given;
 * - attributes (advanced.attributes, name and value), the element tag
 *   (advanced.tag), advanced.id and advanced.classes, printed as given:
 *   judged as the markup they become; a tree node id that is not a plain
 *   token is code, since it is printed into selectors and script;
 * - a loop's design.list.layout, printed inside a script string when the
 *   filter bar is on (Posts_Loop element.php), with a quote, backslash or
 *   angle bracket, and a CSS variable override (override_variables:
 *   cssVariableName and value, plugin/variables/template/macro.twig) with a
 *   brace, semicolon, angle bracket or quote;
 * - a Component instance's overrides (content.content.block: targets
 *   {propertyKey, controlPath} and properties), which the engine writes
 *   into the component's own node at controlPath
 *   (plugin/breakdance-oxygen/components.php): each override is judged as
 *   the property it sets, and one that sets a code element's code property,
 *   at any depth of what it places, is code;
 * - an element's design values (data.properties.design, every breakpoint
 *   and unit style), printed as "property: value" in its rule, judged with
 *   Code_Values::css_value() (a whole {var-<id>} left as it is;
 *   wpmcp-pro#994);
 * - a tree node's data.type, which the renderer uses as the element class
 *   whatever it names (plugin/render/renderer.php getElementFromNodeType()):
 *   anything but an engine element class is code.
 *
 * Global design data (update-builder-content design_system, given its list)
 * is printed raw into the site's CSS, Twig autoescape off
 * (plugin/render/twig.php), so (wpmcp-pro#992):
 *
 * - a selector's name (Breakdance ".breakdance <name>" or a custom name,
 *   plugin/render/renderer.php cssForSelectors(); Oxygen ".<name>", a custom
 *   name and each nested selector's name, plugin/breakdance-oxygen/
 *   selectors.twig) is judged with Code_Values::css_selector(), and each of
 *   its style values with css_value() (a whole {var-<id>} reference, which
 *   Oxygen replaces, is left as it is);
 * - an Oxygen variable's value (value.style, value, a color's value.value;
 *   an image_url also as url(<value>), plugin/variables/template/macro.twig)
 *   and a palette color's or gradient's value (value.value or value,
 *   plugin/global-styles/other/global-css-vars.css.twig), with their
 *   cssVariableName, are judged with css_value().
 * @api pro
 */
final class Breakdance_Code_Fields implements Code_Fields
{
    /** Element types whose content runs or is printed as code. */
    private const CODE_ELEMENTS = [
        'OxygenElements\\PhpCode', 'OxygenElements\\JavaScriptCode', 'OxygenElements\\CssCode', 'OxygenElements\\HtmlCode',
        'EssentialElements\\CodeBlock', 'EssentialElements\\PhpCode', 'EssentialElements\\JavaScriptCode', 'EssentialElements\\CssCode', 'EssentialElements\\HtmlCode',
    ];

    /** The engine's own element class namespaces. */
    private const ELEMENT_CLASS = '/^(EssentialElements|OxygenElements|BreakdanceElements)(\\\\[A-Za-z0-9_]+)+$/';

    /** Code element properties an override may set (at the end of its controlPath or inside the value it places there). */
    private const CODE_PROPERTIES = ['javascript_code', 'php_code', 'css_code', 'html_code', 'code'];

    /** Interaction actions that run script in the browser. */
    private const SCRIPT_ACTIONS = ['javascript_function', 'set_attribute'];

    /** Where the engine's global settings keep the palette's colors and gradients. */
    private const PALETTE = ['settings', 'colors', 'palette'];

    /** A whole variable reference, which Oxygen replaces with var(--<name>) before printing. */
    private const VARIABLE_REFERENCE = '/^\{var-[A-Za-z0-9_-]+\}$/';

    /**
     * @param string $builder     'breakdance' or 'oxygen', named in each code value's kind.
     * @param string $design_list The design list the value is, 'classes', 'variables' or
     *                            'palettes' (update-builder-content design_system), '' for
     *                            a document tree.
     *
     * @api pro
     */
    public function __construct(private readonly string $builder = 'breakdance', private readonly string $design_list = '')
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
        foreach (self::overrides($value) as [$path, , $properties]) {
            // The override placed at controlPath: a code property anywhere
            // in it, at the path's end or inside a value set at a parent
            // path, is code (wpmcp-pro#423, wpmcp-pro#774).
            foreach (Decoded_Tree::nodes($properties) as $placed) {
                foreach (array_intersect_key($placed, array_flip(self::CODE_PROPERTIES)) as $code_value) {
                    foreach (Decoded_Tree::strings($code_value) as $code) {
                        $out[] = Code_Values::of("{$this->builder} component override {$path}", $code);
                    }
                }
            }
            array_push($out, ...$this->code($properties), ...$this->element_design_code(Decoded_Tree::fields($properties)['design'] ?? null));
        }
        foreach (Decoded_Tree::nodes($value) as $node) {
            array_push($out, ...$this->element_code($node), ...$this->query_code($node), ...$this->action_code($node));
            // Custom CSS the engine prints as given: an element's
            // settings.advanced.css and a selector's custom_css (wpmcp-pro#440),
            // a string or a responsive control's breakpoint map, every
            // breakpoint printed (wpmcp-pro#787).
            $advanced = Decoded_Tree::fields(Decoded_Tree::fields($node['settings'] ?? null)['advanced'] ?? null);
            foreach ([...Decoded_Tree::strings($advanced['css'] ?? null), ...Decoded_Tree::strings($node['custom_css'] ?? null)] as $css) {
                if ('' !== trim($css)) {
                    $out[] = Code_Values::of("{$this->builder} css", $css);
                }
            }
            array_push($out, ...$this->printed_value_code($node));
            // An element's design values are printed as "property: value"
            // inside its rule (wpmcp-pro#994).
            $properties = Decoded_Tree::fields(Decoded_Tree::fields($node['data'] ?? null)['properties'] ?? null);
            array_push($out, ...$this->element_design_code($properties['design'] ?? null));
            // The renderer instantiates data.type as the element class (wpmcp-pro#422).
            $type = Decoded_Tree::fields($node['data'] ?? null)['type'] ?? null;
            if (array_key_exists('data', $node) && is_string($type) && ! self::element_class($type)) {
                $out[] = Code_Values::of("{$this->builder} element class", $type);
            }
            // A tree node's id goes into class names, selectors and inline
            // script placeholders unescaped (wpmcp-pro#420).
            $id = $node['id'] ?? null;
            if (array_key_exists('data', $node) && is_scalar($id) && 1 !== preg_match('/^[A-Za-z0-9_-]+$/', (string) $id)) {
                $out[] = Code_Values::of("{$this->builder} node id", (string) $id);
            }
        }
        foreach (Decoded_Tree::strings($value) as $string) {
            if (false === stripos($string, '[breakdance_dynamic') || 0 === (int) preg_match_all('/\[breakdance_dynamic\s[^\]]*\]/i', $string, $tags)) {
                continue;
            }
            foreach ($tags[0] as $tag) {
                if (1 === preg_match('/phpreturn|process_value|code/i', $tag)) {
                    $out[] = Code_Values::of("{$this->builder} dynamic data", $tag);
                }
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
        foreach (self::overrides($value) as [, , $properties]) {
            array_push($out, ...$this->markup($properties));
        }
        foreach (Decoded_Tree::nodes($value) as $node) {
            $tag = $node['tag'] ?? null;
            if (is_string($tag) && '' !== $tag) {
                $out[] = Code_Values::element($tag);
            }
            // advanced.id and advanced.classes are printed into id="" and
            // class="" without escaping (wpmcp-pro#420). The engine decodes
            // the tree as arrays, so a list and an object map of classes or
            // attributes both print (wpmcp-pro#773).
            $id = $node['id'] ?? null;
            if (is_string($id) && '' !== $id) {
                $out[] = Code_Values::raw_attribute('id', $id);
            }
            foreach (Decoded_Tree::fields($node['classes'] ?? null) as $class) {
                if (is_string($class) && '' !== $class) {
                    $out[] = Code_Values::raw_attribute('class', $class);
                }
            }
            foreach (Decoded_Tree::fields($node['attributes'] ?? null) as $attribute) {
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
     * Each Component instance override in $value: its controlPath, its value,
     * and the properties it gives the component's node (the value placed at
     * controlPath), to be judged like that node's own (wpmcp-pro#423).
     *
     * @return list<array{0: string, 1: mixed, 2: array<string, mixed>}>
     */
    private static function overrides(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::nodes($value) as $node) {
            $block = Decoded_Tree::fields($node['block'] ?? null);
            if (! array_key_exists('targets', $block)) {
                continue;
            }
            $properties = Decoded_Tree::fields($block['properties'] ?? null);
            foreach (Decoded_Tree::fields($block['targets']) as $target) {
                $target = Decoded_Tree::fields($target);
                $path   = $target['controlPath'] ?? null;
                $key    = $target['propertyKey'] ?? null;
                if (! is_string($path) || '' === $path || ! is_scalar($key) || ! array_key_exists((string) $key, $properties)) {
                    continue;
                }
                $override = $properties[ (string) $key ];
                $placed   = $override;
                foreach (array_reverse(explode('.', $path)) as $part) {
                    $placed = [$part => $placed];
                }
                $out[] = [$path, $override, $placed];
            }
        }

        return $out;
    }

    /**
     * Values the engine prints into a script string or a CSS variable
     * without escaping (wpmcp-pro#421).
     *
     * @param array<mixed> $node
     * @return list<string>
     */
    private function printed_value_code(array $node): array
    {
        $out    = [];
        $layout = Decoded_Tree::fields(Decoded_Tree::fields($node['design'] ?? null)['list'] ?? null)['layout'] ?? null;
        if (is_string($layout) && false !== strpbrk($layout, '\'"\\<')) {
            $out[] = Code_Values::of("{$this->builder} loop layout", $layout);
        }
        foreach (Decoded_Tree::fields($node['override_variables'] ?? null) as $variable) {
            $variable = Decoded_Tree::fields($variable);
            $strings  = [...Decoded_Tree::strings($variable['cssVariableName'] ?? null), ...Decoded_Tree::strings($variable['value'] ?? null)];
            foreach ($strings as $css) {
                if (false !== strpbrk($css, '{};<\'"')) {
                    $out[] = Code_Values::of("{$this->builder} css variable", $css);
                }
            }
        }

        return $out;
    }

    /**
     * A design list's selector names, style values, variable values and
     * palette color values that break out of their rule (wpmcp-pro#992).
     *
     * @return list<string>
     */
    private function design_code(mixed $value): array
    {
        $selectors = [];
        $values    = [];
        if ('classes' === $this->design_list) {
            foreach (Decoded_Tree::fields($value) as $entry) {
                $entry       = Decoded_Tree::fields($entry);
                $selectors[] = $entry['name'] ?? null;
                $values      = [...$values, ...self::style_values($entry['properties'] ?? null)];
                foreach (Decoded_Tree::fields($entry['children'] ?? null) as $child) {
                    $child       = Decoded_Tree::fields($child);
                    $selectors[] = $child['name'] ?? null;
                    $values      = [...$values, ...self::style_values($child['properties'] ?? null)];
                }
            }
        } elseif ('variables' === $this->design_list) {
            foreach (Decoded_Tree::fields($value) as $entry) {
                $entry    = Decoded_Tree::fields($entry);
                $values[] = $entry['cssVariableName'] ?? null;
                foreach (Decoded_Tree::strings($entry['value'] ?? null) as $string) {
                    $values[] = $string;
                    if ('image_url' === ($entry['type'] ?? null)) {
                        $values[] = "url({$string})";
                    }
                }
            }
        } elseif ('palettes' === $this->design_list) {
            $palette = Decoded_Tree::fields($value);
            foreach (self::PALETTE as $step) {
                $palette = Decoded_Tree::fields($palette[ $step ] ?? null);
            }
            foreach ([...Decoded_Tree::fields($palette['colors'] ?? null), ...Decoded_Tree::fields($palette['gradients'] ?? null)] as $color) {
                $color  = Decoded_Tree::fields($color);
                $values = [...$values, ...Decoded_Tree::strings($color['cssVariableName'] ?? null), ...Decoded_Tree::strings($color['value'] ?? null)];
            }
        }

        $out = [];
        foreach ($selectors as $selector) {
            $code = is_string($selector) ? Code_Values::css_selector("{$this->builder} selector", $selector) : null;
            if (null !== $code) {
                $out[] = $code;
            }
        }
        foreach ($values as $css) {
            $code = is_string($css) ? Code_Values::css_value("{$this->builder} design value", $css) : null;
            if (null !== $code) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * An element's design values (data.properties.design, or a component
     * override placed there) that break out of the element's rule: the
     * engine prints them into the element's CSS template, Twig autoescape
     * off (each element's css.twig, plugin/breakdance-oxygen/selectors.twig
     * css_properties()), a unit value through its style (wpmcp-pro#994).
     *
     * @return list<string>
     */
    private function element_design_code(mixed $design): array
    {
        $out = [];
        foreach (self::style_values($design) as $css) {
            $code = Code_Values::css_value("{$this->builder} design value", $css);
            if (null !== $code) {
                $out[] = $code;
            }
        }

        return $out;
    }

    /**
     * Every style value under a selector's properties but its custom CSS
     * (judged whole as code) and whole variable references.
     *
     * @return list<string>
     */
    private static function style_values(mixed $properties): array
    {
        $out = [];
        foreach (Decoded_Tree::fields($properties) as $key => $item) {
            if ('custom_css' === $key) {
                continue;
            }
            if (is_string($item)) {
                if (1 !== preg_match(self::VARIABLE_REFERENCE, $item)) {
                    $out[] = $item;
                }
                continue;
            }
            array_push($out, ...self::style_values($item));
        }

        return $out;
    }

    /** The root node, an engine element class, or a loaded class extending the engine's element base class. */
    private static function element_class(string $type): bool
    {
        // 'root' is the document's root node, which the renderer never instantiates.
        return 'root' === $type
            || 1 === preg_match(self::ELEMENT_CLASS, $type)
            || (class_exists($type, false) && is_subclass_of($type, '\\Breakdance\\Elements\\Element'));
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private function element_code(array $node): array
    {
        $type = $node['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::CODE_ELEMENTS, true) || ! array_key_exists('properties', $node)) {
            return [];
        }
        $out = [];
        foreach (Decoded_Tree::strings($node['properties']) as $code) {
            $out[] = Code_Values::of("{$this->builder} {$type}", $code);
        }

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private function query_code(array $node): array
    {
        $out = [];
        $php = $node['php'] ?? null;
        if (is_string($php) && '' !== trim($php) && array_key_exists('active', $node)) {
            $out[] = Code_Values::of('php' === $node['active'] ? "{$this->builder} php query (on)" : "{$this->builder} php query", $php);
        }
        $terms = $node['term_query'] ?? null;
        if (is_string($terms) && '' !== trim($terms)) {
            $out[] = Code_Values::of("{$this->builder} term query", $terms);
        }
        if ('custom-php' === ($node['ruleSlug'] ?? null)) {
            $rule  = $node['value'] ?? null;
            $out[] = Code_Values::of("{$this->builder} php condition", is_string($rule) ? $rule : (string) wp_json_encode($rule));
        }

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @return list<string>
     */
    private function action_code(array $node): array
    {
        $name = $node['name'] ?? null;
        if (! is_string($name) || ! in_array($name, self::SCRIPT_ACTIONS, true)) {
            return [];
        }

        return [Code_Values::of("{$this->builder} interaction {$name}", (string) wp_json_encode($node))];
    }
}
