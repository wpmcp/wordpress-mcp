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
 * Where a Thrive Architect layout keeps code it hides from kses, recorded
 * from Thrive Architect 11.3: a Custom HTML element's scripts, stored as
 * [tcb-script ATTRS]...[/tcb-script] (and tcb-noscript) with the body's
 * HTML entities encoded, which Thrive prints as a script element with the
 * body decoded; and a WordPress Content element's markup, stored between
 * ___TVE_SHORTCODE_RAW__ markers with its entities encoded, which Thrive
 * decodes into the page. Both are handed to kses as the markup Thrive
 * prints. The legacy social and post grid configs
 * (__CONFIG_social_default__ and __CONFIG_post_grid__ JSON) have values
 * printed into attributes unescaped (inc/helpers/social.php,
 * inc/classes/class-tcb-post-grid.php), so each value with a quote or an
 * angle bracket is judged as a raw attribute. The rest of a layout is
 * HTML, which kses judges as it is. The custom CSS rows (tve_custom_css,
 * tve_user_custom_css) are code.
 */
final class Thrive_Code_Fields implements Code_Fields
{
    /** Layout rows that hold custom CSS. */
    private const CSS_ROWS = ['tve_custom_css', 'tve_user_custom_css'];

    /** @return list<string> */
    public function code(mixed $value): array
    {
        // The page's custom CSS rows (layout rows keyed by base key), which
        // Thrive prints as given, neutralising only </style and <!--
        // (wpmcp-pro#444).
        $out  = [];
        $rows = Decoded_Tree::fields($value);
        foreach (self::CSS_ROWS as $row) {
            $css = $rows[ $row ] ?? null;
            if (is_string($css) && '' !== trim($css)) {
                $out[] = Code_Values::of("thrive {$row}", $css);
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function markup(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::strings($value) as $string) {
            array_push($out, ...$this->scripts($string), ...$this->raw_content($string), ...$this->configs($string));
        }

        return $out;
    }

    /** @return list<string> the script elements Thrive prints for the [tcb-script] shortcodes in $string */
    private function scripts(string $string): array
    {
        if (false === stripos($string, '[tcb-') || 0 === (int) preg_match_all('/\[(tcb-script|tcb-noscript)([^\]]*)\](.*?)\[\/\1\]/is', $string, $scripts, PREG_SET_ORDER)) {
            return [];
        }
        $out = [];
        foreach ($scripts as $script) {
            $tag   = 'tcb-script' === strtolower($script[1]) ? 'script' : 'noscript';
            $out[] = "<{$tag}{$script[2]}>" . html_entity_decode($script[3], ENT_QUOTES | ENT_HTML5) . "</{$tag}>";
        }

        return $out;
    }

    /** @return list<string> the attributes Thrive prints from the legacy social and post grid configs in $string (wpmcp-pro#430) */
    private function configs(string $string): array
    {
        if (false === strpos($string, '__CONFIG_') || 0 === (int) preg_match_all('/__CONFIG_(social_default|post_grid)__(.+?)__CONFIG_\1__/s', $string, $configs)) {
            return [];
        }
        $out = [];
        foreach ($configs[2] as $json) {
            // Thrive stores \u and \" as _tveutf8_ and _tve_quote_ (tve_json_utf8_slashit()).
            $config = json_decode(str_replace(['_tveutf8_', '_tve_quote_'], ['\\u', '\\"'], $json), true);
            foreach (Decoded_Tree::strings($config) as $text) {
                if (false !== strpbrk($text, '"\'<>')) {
                    $out[] = Code_Values::raw_attribute('data-config', $text);
                }
            }
        }

        return $out;
    }

    /** @return list<string> the markup Thrive decodes from the raw content markers in $string */
    private function raw_content(string $string): array
    {
        if (false === strpos($string, '___TVE_SHORTCODE_RAW__') || 0 === (int) preg_match_all('/___TVE_SHORTCODE_RAW__(.*?)__TVE_SHORTCODE_RAW___/s', $string, $raws)) {
            return [];
        }

        return array_map(static fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES | ENT_HTML5), $raws[1]);
    }
}
