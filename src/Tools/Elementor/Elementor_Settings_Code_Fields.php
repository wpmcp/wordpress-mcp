<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\Safety\Code_Fields;
use WPMCP\Safety\Code_Values;
use WPMCP\Safety\Decoded_Tree;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where an Elementor document's page settings (`_elementor_page_settings`,
 * a page's, a popup's or the kit's) keep code, recorded from Elementor 4.3
 * and Elementor Pro 4.3 (wpmcp-pro#994). Elementor itself only runs kses
 * over the settings, which keeps braces and semicolons, so:
 *
 * - the kit's custom_css: Elementor Pro prints it as given into the kit's
 *   CSS, which loads on every page (modules/custom-css/module.php
 *   add_page_settings_css(), add_raw_css()), so like WordPress's Additional
 *   CSS (edit_css, which needs unfiltered_html) any non-empty value is code.
 *   A page's or popup's custom CSS stays editable as Elementor's own editor
 *   allows (kses only; wpmcp-pro#479, #482);
 * - the kit's global typography (system_typography, custom_typography) and
 *   colors (system_colors, custom_colors): each field is printed as
 *   `--e-global-typography-<_id>-<field>: <value>` (font-family as
 *   "<value>") or `--e-global-color-<_id>: <value>`, the value as stored
 *   (core/kits/documents/tabs/global-typography.php and global-colors.php
 *   selectors; core/files/css/base.php parse_property_placeholder(),
 *   Base_Data_Control::get_style_value()). Every string under a
 *   typography_* field or a color is judged with Code_Values::css_value(),
 *   and the _id, printed inside the property name, with css_selector().
 *
 * Other style settings (a page's or the kit's theme style controls) are
 * printed the same way but are not listed here.
 * @api pro
 */
final class Elementor_Settings_Code_Fields implements Code_Fields
{
    private const TOKEN_LISTS = ['system_typography', 'custom_typography', 'system_colors', 'custom_colors'];

    /**
     * @param bool $kit Whether the settings are the kit's (site-wide custom CSS).
     *
     * @api pro
     */
    public function __construct(private readonly bool $kit = true)
    {
    }

    /**
     * Whether a post is an Elementor kit: the active one, or any post
     * Elementor stores as a kit document.
     *
     * @api pro
     */
    public static function is_kit(int $post_id): bool
    {
        return $post_id > 0 && ($post_id === Elementor_Kit_Data::active_kit_id() || 'kit' === get_post_meta($post_id, '_elementor_template_type', true));
    }

    /**
     * @return list<string>
     *
     * @api pro
     */
    public function code(mixed $value): array
    {
        $out = [];
        foreach (Decoded_Tree::nodes($value) as $node) {
            $css = $node['custom_css'] ?? null;
            if ($this->kit && is_string($css) && '' !== trim($css)) {
                $out[] = Code_Values::of('elementor custom css', $css);
            }
            foreach (self::TOKEN_LISTS as $list) {
                foreach (Decoded_Tree::fields($node[ $list ] ?? null) as $entry) {
                    array_push($out, ...self::token_code(Decoded_Tree::fields($entry)));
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
        return [];
    }

    /**
     * @param array<mixed> $entry
     * @return list<string>
     */
    private static function token_code(array $entry): array
    {
        $out = [];
        $id  = $entry['_id'] ?? null;
        if (is_string($id)) {
            $out[] = Code_Values::css_selector('elementor global token id', $id);
        }
        foreach ($entry as $key => $field) {
            if ('color' === $key || str_starts_with((string) $key, 'typography_')) {
                foreach (Decoded_Tree::strings($field) as $css) {
                    $out[] = Code_Values::css_value('elementor global token', $css);
                }
            }
        }

        return array_values(array_filter($out, 'is_string'));
    }
}
