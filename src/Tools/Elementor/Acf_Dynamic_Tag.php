<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\Integrations\ACF_Schema;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The acf_field shorthand of set-dynamic-tag (wpmcp-pro#770): resolve an ACF
 * field by name or key, pick the Elementor Pro ACF tag for its type and build
 * the key setting those tags read ("<field key>:<field name>"). fields()
 * lists every ACF field one of those tags can read, for list-dynamic-tags
 * fields=true (wpmcp-pro#771).
 * @api pro
 */
final class Acf_Dynamic_Tag
{
    /** Field types with their own Elementor Pro ACF tag. */
    private const OWN_TAG = [
        'image'            => 'acf-image',
        'gallery'          => 'acf-gallery',
        'file'             => 'acf-file',
        'color_picker'     => 'acf-color',
        'number'           => 'acf-number',
        'date_time_picker' => 'acf-date-time',
        'url'              => 'acf-url',
        'page_link'        => 'acf-url',
        'post_object'      => 'acf-url',
        'relationship'     => 'acf-url',
        'taxonomy'         => 'acf-url',
    ];

    /** The other field types acf-text takes, as Elementor Pro lists them. */
    private const TEXT_TYPES = ['text', 'textarea', 'email', 'password', 'wysiwyg', 'select', 'checkbox', 'radio', 'true_false', 'oembed', 'google_map', 'date_picker', 'time_picker'];

    /**
     * @return array{tag_name:string,key:string}|\WP_Error
     * @api pro
     */
    public static function resolve(string $selector, int $post_id): array|\WP_Error
    {
        if (! function_exists('acf_get_field_groups') || ! function_exists('acf_maybe_get_field')) {
            return new \WP_Error('acf_inactive', 'acf_field needs ACF (Advanced Custom Fields), which is not active on this site.');
        }

        $field = ACF_Schema::resolve_field($selector, $post_id);
        $type  = is_array($field) && is_string($field['type'] ?? null) ? $field['type'] : '';
        $key   = is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : '';
        $name  = is_array($field) && is_string($field['name'] ?? null) ? $field['name'] : '';
        if ('' === $key || '' === $name) {
            $near = self::nearest($selector);
            return new \WP_Error(
                'unknown_acf_field',
                sprintf("No ACF field '%s' here.%s Nothing was written.", $selector, [] !== $near ? ' Nearest: ' . implode(', ', $near) . '.' : ''),
                ['suggestions' => $near]
            );
        }

        $tag = self::tag_for($type);
        if ('' === $tag) {
            return new \WP_Error('unsupported_acf_field', "ACF field '{$name}' has type \"{$type}\", which no Elementor Pro ACF tag reads. Nothing was written.");
        }

        return ['tag_name' => $tag, 'key' => $key . ':' . $name];
    }

    /**
     * The categories each Elementor Pro ACF tag declares (get_categories() in
     * elementor-pro/modules/dynamic-tags/acf/tags, 4.3), used when the tag is
     * not registered to ask.
     */
    private const TAG_CATEGORIES = [
        'acf-text'      => ['text', 'post_meta'],
        'acf-image'     => ['image'],
        'acf-gallery'   => ['gallery'],
        'acf-file'      => ['media'],
        'acf-color'     => ['color'],
        'acf-number'    => ['number', 'post_meta'],
        'acf-date-time' => ['datetime'],
        'acf-url'       => ['url', 'svg'],
    ];

    /**
     * The Elementor Pro ACF tag that reads an ACF field type, or '' for none.
     *
     * @api pro
     */
    public static function tag_for(string $type): string
    {
        return self::OWN_TAG[ $type ] ?? (in_array($type, self::TEXT_TYPES, true) ? 'acf-text' : '');
    }

    /**
     * @return array<int,string>
     *
     * @api pro
     */
    public static function tag_categories(string $tag): array
    {
        return self::TAG_CATEGORIES[ $tag ] ?? [];
    }

    /**
     * Every top-level ACF field an Elementor Pro ACF tag can read: name, key,
     * type, field group and the tag, ready for set-dynamic-tag acf_field.
     * Field types no tag reads are named in skipped. Empty when ACF is
     * inactive.
     *
     * @return array{fields:array<int,array<string,string>>,skipped:array<int,string>}
     * @api pro
     */
    public static function fields(): array
    {
        $fields  = [];
        $skipped = [];
        // The same switch the dynamic sources catalog reads, so a test or a
        // site that turns ACF discovery off turns it off here too.
        $acf_api = function_exists('acf_get_field_groups') && function_exists('acf_get_fields');
        if (! $acf_api || ! (bool) apply_filters('wpmcp_dynamic_sources_acf_active', $acf_api)) {
            return ['fields' => $fields, 'skipped' => $skipped];
        }

        foreach ((array) acf_get_field_groups() as $group) {
            foreach ((array) acf_get_fields($group) as $field) {
                if (! is_array($field)) {
                    continue;
                }
                $name = is_string($field['name'] ?? null) ? $field['name'] : '';
                $key  = is_string($field['key'] ?? null) ? $field['key'] : '';
                if ('' === $name || '' === $key) {
                    continue;
                }
                $type = is_string($field['type'] ?? null) ? $field['type'] : '';
                $tag  = self::tag_for($type);
                if ('' === $tag) {
                    $skipped[] = $name;
                    continue;
                }
                $fields[] = [
                    'name'  => $name,
                    'key'   => $key,
                    'type'  => $type,
                    'group' => is_array($group) && is_scalar($group['title'] ?? null) ? (string) $group['title'] : '',
                    'tag'   => $tag,
                ];
            }
        }

        return ['fields' => $fields, 'skipped' => $skipped];
    }

    /**
     * Up to three ACF field names closest to $selector, from the site's ACF
     * field groups (fields()), bindable or not.
     *
     * @return array<int,string>
     */
    private static function nearest(string $selector): array
    {
        $found = self::fields();
        $names = array_merge(array_column($found['fields'], 'name'), $found['skipped']);
        $distance = [];
        foreach ($names as $name) {
            $distance[ $name ] = levenshtein(strtolower($selector), strtolower($name));
        }
        asort($distance);

        return array_slice(array_map('strval', array_keys($distance)), 0, 3);
    }
}
