<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * List the Elementor dynamic tags registered on this site (name, title, group,
 * categories), optionally filtered by group. The categories (text, url, image,
 * color, ...) say which controls a tag fits, so an agent can match a tag to a
 * setting (wpmcp-pro#767). settings summarizes the tag's own controls (name,
 * type, option keys of a select) so tag_settings can be filled without
 * guessing (wpmcp-pro#768). Most tags come from Elementor Pro, so the list is
 * short or empty without it. fields=true lists the ACF fields usable as
 * dynamic sources instead, each with the ACF tag and the categories it fits
 * (wpmcp-pro#771). Read-only.
 */
final class List_Dynamic_Tags
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function handle(array $args): array
    {
        if (true === ($args['fields'] ?? false)) {
            return self::acf_fields();
        }

        $filter = sanitize_text_field(\WPMCP\Integrations\Typed::str($args['group'] ?? ''));

        $manager = self::manager();
        if (null === $manager) {
            return ['tags' => [], 'count' => 0];
        }

        $tags = [];
        foreach ($this->tag_names($manager) as $name) {
            $info = $this->tag_info($manager, $name);
            if ('' !== $filter && $info['group'] !== $filter) {
                continue;
            }
            $tags[] = $info;
        }

        return ['tags' => $tags, 'count' => count($tags)];
    }

    /**
     * The ACF fields an Elementor Pro ACF tag can read, each with that tag and
     * the categories it fits (read from the registered tag, else the ones
     * Elementor Pro declares). Empty, not an error, when ACF is inactive.
     *
     * @return array{fields:array<int,array<string,mixed>>,count:int,skipped?:array<int,string>}
     */
    private static function acf_fields(): array
    {
        $found   = Acf_Dynamic_Tag::fields();
        $manager = self::manager();
        $known   = [];
        $fields  = [];
        foreach ($found['fields'] as $field) {
            $tag = $field['tag'];
            if (! array_key_exists($tag, $known)) {
                $known[ $tag ] = self::registered_categories($manager, $tag) ?? Acf_Dynamic_Tag::tag_categories($tag);
            }
            $field['categories'] = $known[ $tag ];
            $fields[]            = $field;
        }

        $out = ['fields' => $fields, 'count' => count($fields)];
        if ([] !== $found['skipped']) {
            $out['skipped'] = $found['skipped'];
        }
        return $out;
    }

    /** @return array<int,string>|null the categories of a registered tag, null when it is not registered. */
    private static function registered_categories(?object $manager, string $name): ?array
    {
        if (null === $manager || ! method_exists($manager, 'get_tags') || ! method_exists($manager, 'create_tag')) {
            return null;
        }
        $tags = $manager->get_tags();
        if (! is_array($tags) || ! isset($tags[ $name ])) {
            return null;
        }
        try {
            $tag = $manager->create_tag(null, $name, []);
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($tag) ? self::categories($tag) : null;
    }

    /** Elementor's dynamic tags manager when available. */
    private static function manager(): ?object
    {
        if (! class_exists('\\Elementor\\Plugin')) {
            return null;
        }
        $instance = \Elementor\Plugin::instance();
        $manager  = is_object($instance) && isset($instance->dynamic_tags) ? $instance->dynamic_tags : null;

        return is_object($manager) ? $manager : null;
    }

    /** @return array<int,string> */
    private function tag_names(object $manager): array
    {
        if (! method_exists($manager, 'get_tags')) {
            return [];
        }
        $tags = $manager->get_tags();
        return is_array($tags) ? array_keys($tags) : [];
    }

    /** @return array{name:string,title:string,group:string,categories:array<int,string>,settings:array<int,array<string,mixed>>} */
    private function tag_info(object $manager, string $name): array
    {
        try {
            $tag = method_exists($manager, 'create_tag') ? $manager->create_tag(null, $name, []) : null;
        } catch (\Throwable $e) {
            $tag = null;
        }

        if (! is_object($tag)) {
            return ['name' => $name, 'title' => $name, 'group' => '', 'categories' => [], 'settings' => []];
        }

        $group = method_exists($tag, 'get_group') ? $tag->get_group() : '';
        if (is_array($group)) {
            $group = \WPMCP\Integrations\Typed::str($group[0] ?? '');
        }

        $title = method_exists($tag, 'get_title') ? $tag->get_title() : $name;

        return [
            'name'       => $name,
            'title'      => is_scalar($title) ? (string) $title : $name,
            'group'      => is_scalar($group) ? (string) $group : '',
            'categories' => self::categories($tag),
            'settings'   => self::settings($tag),
        ];
    }

    /** Control types that hold no value: layout and notices. */
    private const NO_VALUE_TYPES = ['section', 'heading', 'divider', 'raw_html', 'alert', 'notice', 'deprecated_notice', 'tabs', 'tab', 'popover_toggle'];

    /** At most this many option keys per select; the rest are counted in more. */
    private const MAX_OPTIONS = 12;

    /**
     * The tag's own controls as name, type and, for a select, its option
     * keys. The advanced section (before, after, fallback) every tag shares is
     * left out to keep the list compact.
     *
     * @return array<int,array<string,mixed>>
     */
    private static function settings(object $tag): array
    {
        // Read the stack as the editor builds it: outside REST and wp-admin
        // (WP-CLI, tests) Elementor drops a select's options from it.
        try {
            $controls = method_exists($tag, 'get_controls') ? ( new Widget_Schema_Builder() )->editor_controls($tag) : [];
        } catch (\Throwable $e) {
            $controls = [];
        }

        $out = [];
        foreach ($controls as $name => $control) {
            if (! is_array($control) || ! is_string($control['type'] ?? null)) {
                continue;
            }
            if (in_array($control['type'], self::NO_VALUE_TYPES, true) || 'advanced' === ($control['section'] ?? '')) {
                continue;
            }

            $entry   = ['name' => $name, 'type' => $control['type']];
            $options = $control['options'] ?? null;
            if (is_array($options) && [] !== $options) {
                $keys = array_map('strval', array_keys($options));
                $entry['options'] = array_slice($keys, 0, self::MAX_OPTIONS);
                if (count($keys) > self::MAX_OPTIONS) {
                    $entry['more'] = count($keys) - self::MAX_OPTIONS;
                }
            }
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The tag's categories as strings, the values Elementor matches against a
     * control's dynamic categories (also read by Dynamic_Tag_Fit).
     *
     * @return array<int,string>
     */
    public static function categories(object $tag): array
    {
        try {
            $categories = method_exists($tag, 'get_categories') ? $tag->get_categories() : [];
        } catch (\Throwable $e) {
            $categories = [];
        }

        $out = [];
        foreach (is_array($categories) ? $categories : [] as $category) {
            if (is_string($category) && '' !== $category) {
                $out[] = $category;
            }
        }

        return $out;
    }
}
