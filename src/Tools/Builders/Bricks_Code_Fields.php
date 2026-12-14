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
 * @api pro
 */
final class Bricks_Code_Fields implements Code_Fields
{
    /** The values of a running code element. */
    private const CODE_ELEMENT_KEYS = ['code', 'cssCode', 'javascriptCode', 'useDynamicData'];

    /** Bricks' own breakpoints; custom ones are in the bricks_breakpoints option. */
    private const BREAKPOINTS = ['desktop', 'tablet_portrait', 'mobile_landscape', 'mobile_portrait'];

    /**
     * @return list<string>
     *
     * @api pro
     */
    public function code(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::nodes($value) as $node) {
            array_push($out, ...$this->element_code($node), ...$this->interaction_code($node));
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
