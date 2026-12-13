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
 * Where a Divi layout hides markup from kses, recorded from Divi 5.18: Divi
 * 5 block attributes (parsed blocks, so their JSON escapes are already
 * undone), and Divi 4 shortcodes, which Divi 5 still renders.
 *
 * - A Divi 4 code module ([et_pb_code], [et_pb_fullwidth_code]) prints its
 *   body as is, and for an older module Divi decodes the body's HTML
 *   entities first, so the decoded body is judged as markup. A Divi 5 code
 *   module's value is judged as it is, like any decoded value.
 * - Attributes (module.decoration.attributes, name and value), the
 *   element tag (module.advanced.html elementType, printed after
 *   tag_escape() only) and interactions that set an attribute
 *   (attributeName, attributeValue): judged as the markup they become.
 *
 * - Custom CSS (css.<breakpoint>.<state>.<field>, Options/Css/CssStyleUtils.php):
 *   freeForm is a whole rule set and a module's own custom CSS fields
 *   are printed as given, so both are code; mainElement, before and after
 *   stay editable unless the value breaks out of its rule
 *   (Code_Values::css_value()).
 */
final class Divi_Code_Fields implements Code_Fields
{
    /** @return list<string> */
    public function code(mixed $value): array
    {
        // Divi 5 prints dynamic content with enable_html on as raw HTML when
        // the post's author has unfiltered_html (wpmcp-pro#432), so such a
        // dynamic content value is code. Read in the stored block JSON
        // (quotes as \u0022) and decoded.
        $out = [];
        foreach (Decoded_Tree::strings($value) as $string) {
            if (false === strpos($string, '$variable(') || false === strpos($string, 'enable_html')) {
                continue;
            }
            $plain = str_replace(['\\u0022', '\\"'], '"', $string);
            if (0 === (int) preg_match_all('/\$variable\((\{.*?\})\)\$/s', $plain, $found)) {
                continue;
            }
            foreach ($found[1] as $json) {
                $decoded  = json_decode($json, true);
                $settings = is_array($decoded) && is_array($decoded['value'] ?? null) && is_array($decoded['value']['settings'] ?? null) ? $decoded['value']['settings'] : null;
                $html     = null === $settings ? 1 === preg_match('/"enable_html"\s*:\s*"on"/', $json) : 'on' === ($settings['enable_html'] ?? null);
                if ($html) {
                    $out[] = Code_Values::of('divi dynamic html', $json);
                }
            }
        }

        array_push($out, ...self::custom_css($value));

        return $out;
    }

    /**
     * Divi 5 custom CSS values that are code (wpmcp-pro#437).
     *
     * @return list<string>
     */
    private static function custom_css(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::nodes($value) as $node) {
            foreach (Decoded_Tree::fields($node['css'] ?? null) as $states) {
                foreach (Decoded_Tree::fields($states) as $fields) {
                    foreach (Decoded_Tree::fields($fields) as $name => $css) {
                        if (! is_string($css) || '' === $css) {
                            continue;
                        }
                        $kind = 'divi custom css ' . $name;
                        $code = in_array($name, ['mainElement', 'before', 'after'], true) ? Code_Values::css_value($kind, $css) : Code_Values::of($kind, $css);
                        if (null !== $code) {
                            $out[] = $code;
                        }
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function markup(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::strings($value) as $string) {
            if (false === strpos($string, '_code') || 0 === (int) preg_match_all('/\[(et_pb_code|et_pb_fullwidth_code)\b[^\]]*\](.*?)\[\/\1\]/s', $string, $modules)) {
                continue;
            }
            foreach ($modules[2] as $body) {
                $out[] = html_entity_decode($body, ENT_QUOTES | ENT_HTML5);
            }
        }
        foreach (Decoded_Tree::nodes($value) as $node) {
            $tag = $node['elementType'] ?? null;
            if (is_string($tag) && '' !== $tag) {
                $out[] = Code_Values::element($tag);
            }
            $set = $node['attributeName'] ?? null;
            if (is_string($set) && '' !== $set) {
                $text  = $node['attributeValue'] ?? '';
                $out[] = Code_Values::attribute($set, is_scalar($text) ? (string) $text : '');
            }
            $attributes = $node['attributes'] ?? null;
            if (! is_array($attributes) || ! array_is_list($attributes)) {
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
}
