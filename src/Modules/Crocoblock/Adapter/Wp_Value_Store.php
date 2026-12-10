<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

use WPMCP\Api\V1\Attribute\Provides;
use WPMCP\Modules\Crocoblock\Value\Field_Spec;
use WPMCP\Modules\Crocoblock\Value\Value_Target;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetEngine field values in WordPress (wpmcp-pro#329, phase 1b). Field
 * definitions come from jet_engine()->meta_boxes->get_fields_for_context()
 * (post_type, taxonomy and user contexts: meta boxes plus the fields of
 * JetEngine's own post types and taxonomies) and from each options page's
 * raw fields. Option keys come through JetEngine's own field-options filter,
 * so a manual list is checked and a dynamic source (glossary, query) is not.
 *
 * Meta values are written with update_{post,term,user}_meta and options
 * pages through the page's own update_options() (with its updated hooks),
 * after the sanitizer JetEngine's editor applies to the field type. Options
 * page values are stored slashed and read unslashed, as JetEngine does.
 */
#[Provides(Value_Store::class)]
final class Wp_Value_Store implements Value_Store
{
    private const CONTEXTS = [ 'post' => 'post_type', 'term' => 'taxonomy', 'user' => 'user' ];

    public function present(): bool
    {
        return function_exists('jet_engine');
    }

    public function target(string $object_type, int|string $id): ?Value_Target
    {
        if ('options_page' === $object_type) {
            return null === $this->page((string) $id) ? null : new Value_Target('options_page', (string) $id);
        }
        $id = (int) $id;
        if ($id < 1) {
            return null;
        }
        if ('post' === $object_type) {
            $post = get_post($id);
            return $post instanceof \WP_Post ? new Value_Target('post', $id, $post->post_type) : null;
        }
        if ('term' === $object_type) {
            $term = get_term($id);
            return $term instanceof \WP_Term ? new Value_Target('term', $id, $term->taxonomy, $term->slug) : null;
        }
        return 'user' === $object_type && false !== get_userdata($id) ? new Value_Target('user', $id) : null;
    }

    /** @return array<string, Field_Spec> */
    public function fields(Value_Target $target): array
    {
        $configs = [];
        if ('options_page' === $target->object_type) {
            $page    = $this->page((string) $target->id);
            $configs = null === $page ? [] : self::list($page->meta_box ?? []);
        } else {
            $boxes = $this->meta_boxes();
            if (null !== $boxes && method_exists($boxes, 'get_fields_for_context')) {
                $found = $boxes->get_fields_for_context(self::CONTEXTS[ $target->object_type ] ?? '', 'user' === $target->object_type ? null : $target->subtype);
                if ('user' === $target->object_type) {
                    foreach (is_array($found) ? $found : [] as $group) {
                        $configs = array_merge($configs, self::list($group));
                    }
                } else {
                    $configs = self::list($found);
                }
            }
        }

        $out = [];
        foreach ($configs as $config) {
            if ('field' !== ($config['object_type'] ?? 'field')) {
                continue;
            }
            $spec = $this->spec($config);
            if ($spec->holds_value()) {
                $out[ $spec->name ] = $spec;
            }
        }
        return $out;
    }

    public function read(Value_Target $target, string $key): mixed
    {
        if ('options_page' === $target->object_type) {
            $page = $this->page((string) $target->id);
            if (null === $page) {
                return null;
            }
            if (self::separate($page)) {
                $value = get_option(self::option_name($page, $key), null);
            } else {
                $all   = get_option((string) $target->id, []);
                $value = is_array($all) && array_key_exists($key, $all) ? $all[ $key ] : null;
            }
            return null === $value ? null : wp_unslash($value);
        }
        $type = $target->object_type;
        $id   = (int) $target->id;
        if (! metadata_exists($type, $id, $key)) {
            return null;
        }
        return get_metadata($type, $id, $key, true);
    }

    /**
     * @param array<string, array{spec: Field_Spec, value: mixed}> $values
     * @return array<string, mixed>
     */
    public function write(Value_Target $target, array $values): array
    {
        if ('options_page' === $target->object_type) {
            $page = $this->page((string) $target->id);
            if (null !== $page && method_exists($page, 'update_options')) {
                $data = [];
                foreach ($values as $key => $item) {
                    $clean        = $this->sanitize($item['spec'], $item['value']);
                    $data[ $key ] = null === $clean ? '' : wp_slash($clean);
                }
                $page->update_options($data, false, false);
            }
        } else {
            $type = $target->object_type;
            $id   = (int) $target->id;
            foreach ($values as $key => $item) {
                $clean = $this->sanitize($item['spec'], $item['value']);
                if (null === $clean) {
                    delete_metadata($type, $id, $key);
                } else {
                    update_metadata($type, $id, $key, wp_slash($clean));
                }
            }
        }

        $out = [];
        foreach (array_keys($values) as $key) {
            $out[ $key ] = $this->read($target, $key);
        }
        return $out;
    }

    public function sanitize(Field_Spec $spec, mixed $value): mixed
    {
        if ('repeater' === $spec->type && is_array($value)) {
            $rows = [];
            foreach ($value as $row_key => $row) {
                $out = [];
                foreach (is_array($row) ? $row : [] as $key => $item) {
                    $child       = $spec->children[ (string) $key ] ?? null;
                    $out[ $key ] = null === $child ? $item : $this->sanitize($child, $item);
                }
                $rows[ $row_key ] = $out;
            }
            return $rows;
        }
        if (is_array($value)) {
            return map_deep($value, static fn (mixed $item): mixed => is_string($item) ? sanitize_text_field($item) : $item);
        }
        if (! is_string($value)) {
            return $value;
        }

        return match ($spec->type) {
            'text'     => wp_kses_post($value),
            'wysiwyg'  => function_exists('jet_engine_sanitize_wysiwyg') ? jet_engine_sanitize_wysiwyg($value) : wp_kses_post($value),
            'textarea' => $this->textarea($spec, $value),
            default    => sanitize_text_field($value),
        };
    }

    /** @return list<array{slug: string, title: string, storage: string, fields: int}> */
    public function pages(): array
    {
        $out = [];
        foreach ($this->registered_pages() as $slug => $page) {
            $labels = self::args($page)['labels'] ?? null;
            $name   = is_array($labels) ? ($labels['name'] ?? null) : null;
            $out[]  = [
                'slug'    => $slug,
                'title'   => is_scalar($name) ? (string) $name : $slug,
                'storage' => self::separate($page) ? 'separate' : 'default',
                'fields'  => count($this->fields(new Value_Target('options_page', $slug))),
            ];
        }
        return $out;
    }

    public function can_edit_page(string $slug): bool
    {
        $page = $this->page($slug);
        $cap  = null === $page ? null : (self::args($page)['capability'] ?? null);
        return null !== $page && current_user_can(is_string($cap) && '' !== $cap ? $cap : 'manage_options');
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    public function page_option_names(string $slug, array $keys): array
    {
        $page = $this->page($slug);
        if (null === $page) {
            return [];
        }
        if (! self::separate($page)) {
            return [ $slug ];
        }
        return array_map(static fn (string $key): string => self::option_name($page, $key), $keys);
    }

    public function exists(int $id, string $kind): bool
    {
        $post = get_post($id);
        return $post instanceof \WP_Post && ( 'attachment' !== $kind || 'attachment' === $post->post_type );
    }

    public function url_of(int $id): string
    {
        $url = wp_get_attachment_url($id);
        return is_string($url) ? $url : '';
    }

    /**
     * Raw "textarea" fields keep markup as JetEngine does only for a user
     * allowed to post unfiltered HTML; anyone else gets safe HTML.
     */
    private function textarea(Field_Spec $spec, string $value): string
    {
        if ('plain_text' === $spec->text_format) {
            return sanitize_textarea_field($value);
        }
        if ('safe_html' === $spec->text_format || ! current_user_can('unfiltered_html')) {
            return wp_kses_post($value);
        }
        return wp_check_invalid_utf8($value, true);
    }

    /** @param array<mixed> $config */
    private function spec(array $config): Field_Spec
    {
        $children = [];
        if ('repeater' === ($config['type'] ?? '')) {
            foreach (self::list($config['repeater-fields'] ?? []) as $child) {
                $spec = $this->spec($child);
                if ($spec->holds_value()) {
                    $children[ $spec->name ] = $spec;
                }
            }
        }
        return Field_Spec::from_config($config, $this->options($config), $children);
    }

    /**
     * The option keys of a choice field, through JetEngine's own options
     * filter; null when they come from a dynamic source or there are none.
     *
     * @param array<mixed> $config
     * @return list<string>|null
     */
    private function options(array $config): ?array
    {
        if (! in_array($config['type'] ?? '', [ 'select', 'radio', 'checkbox' ], true)) {
            return null;
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- invoking JetEngine's own field-options filter, not defining one.
        $options = apply_filters('jet-engine/meta-fields/field-options', [], $config);
        if (! is_array($options) || [] === $options) {
            return null;
        }
        $keys = [];
        foreach ($options as $index => $option) {
            $key    = is_array($option) && array_key_exists('key', $option) ? $option['key'] : $index;
            $keys[] = is_scalar($key) ? (string) $key : '';
        }
        return array_values(array_unique($keys));
    }

    private function engine(): ?object
    {
        if (! function_exists('jet_engine')) {
            return null;
        }
        $engine = jet_engine();
        return is_object($engine) ? $engine : null;
    }

    private function meta_boxes(): ?object
    {
        $engine = $this->engine();
        $boxes  = null === $engine ? null : ($engine->meta_boxes ?? null);
        return is_object($boxes) ? $boxes : null;
    }

    /**
     * An options page's arguments (labels, capability, fields...).
     *
     * @return array<mixed>
     */
    private static function args(object $page): array
    {
        $args = $page->page ?? null;
        return is_array($args) ? $args : [];
    }

    private static function separate(object $page): bool
    {
        return 'separate' === ($page->storage_type ?? 'default');
    }

    /** The option a field of a separate-storage page lives in. */
    private static function option_name(object $page, string $key): string
    {
        $name = method_exists($page, 'get_separate_option_name') ? $page->get_separate_option_name($key) : $key;
        return is_string($name) ? $name : $key;
    }

    /** @return array<string, object> */
    private function registered_pages(): array
    {
        $engine = $this->engine();
        $pages  = null === $engine ? null : ($engine->options_pages ?? null);
        $out    = [];
        foreach (is_object($pages) && is_array($pages->registered_pages ?? null) ? $pages->registered_pages : [] as $slug => $page) {
            if (is_object($page) && method_exists($page, 'update_options')) {
                $out[ (string) $slug ] = $page;
            }
        }
        return $out;
    }

    private function page(string $slug): ?object
    {
        return '' === $slug ? null : ($this->registered_pages()[ $slug ] ?? null);
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], 'is_array'));
    }
}
