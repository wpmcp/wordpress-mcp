<?php

namespace WPMCP\Integrations;

use WPMCP\Tools\Meta\Meta_Write_Policy;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Meta Box custom-fields integration (wpmcp/metabox-read + metabox-write),
 * delegating to Meta Box's public API (rwmb_meta / rwmb_set_meta / the meta_box
 * registry, verified against Meta Box 5.x). Mirrors the ACF integration's
 * posture: reads are open; the write op is default-off (opt in via the
 * wpmcp_enable_metabox_write filter) and snapshots the post, since Meta Box
 * values are ordinary postmeta and rollback-operation restores them exactly.
 */
class Meta_Box_Integration extends Integration_Dispatcher
{
    public function integration(): string
    {
        return 'metabox';
    }

    public function is_available(): bool
    {
        return function_exists('rwmb_meta') && function_exists('rwmb_set_meta');
    }

    protected function summary(): string
    {
        return 'Meta Box (registered meta boxes and per-post custom field values)';
    }

    protected function operations(): array
    {
        return [
            'list-meta-boxes' => [
                'mode'         => 'read',
                'description'  => 'List registered Meta Box meta boxes: id, title, post types, and their field ids/types',
                'input_schema' => [ 'type' => 'object', 'properties' => [] ],
                'handler'      => function (): array {
                    $boxes = [];
                    foreach (self::registry_boxes() as $box) {
                        $config = is_object($box) && isset($box->meta_box) ? (array) $box->meta_box : (array) $box;
                        $fields = [];
                        foreach ((array) ($config['fields'] ?? []) as $field) {
                            $field    = (array) $field;
                            $fields[] = [
                                'id'   => (string) ($field['id'] ?? ''),
                                'name' => (string) ($field['name'] ?? ($field['id'] ?? '')),
                                'type' => (string) ($field['type'] ?? ''),
                            ];
                        }
                        $boxes[] = [
                            'id'         => (string) ($config['id'] ?? ''),
                            'title'      => (string) ($config['title'] ?? ''),
                            'post_types' => array_values((array) ($config['post_types'] ?? [])),
                            'fields'     => $fields,
                        ];
                    }
                    return [ 'meta_boxes' => $boxes, 'total' => count($boxes) ];
                },
            ],
            'get-fields' => [
                'mode'         => 'read',
                'objects'      => [ 'post_id' => 'post' ],
                'description'  => 'Read a post\'s Meta Box field values for the given field keys, via rwmb_meta()',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'post_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                        'keys'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    ],
                    'required'   => [ 'post_id', 'keys' ],
                ],
                'validate'     => static fn (array $args): ?array => self::field_refusal($args['post_id'] ?? 0, (array) ($args['keys'] ?? [])),
                'handler'      => function (array $args): array {
                    $post_id = (int) $args['post_id'];
                    $values  = [];
                    foreach ((array) $args['keys'] as $key) {
                        $key            = (string) $key;
                        $values[$key]   = rwmb_meta($key, [], $post_id);
                    }
                    return [ 'post_id' => $post_id, 'fields' => $values ];
                },
            ],
            'update-fields' => [
                'mode'               => 'write',
                'objects'            => [ 'post_id' => 'post' ],
                'description'        => 'Set one or more Meta Box field values on a post via rwmb_set_meta(). Snapshotted on the post target; restorable with rollback-operation. Disabled by default (site opts in via the wpmcp_enable_metabox_write filter)',
                'enabled_by_default' => (bool) apply_filters('wpmcp_enable_metabox_write', false),
                'opt_in_filter'      => 'wpmcp_enable_metabox_write',
                'input_schema'       => [
                    'type'       => 'object',
                    'properties' => [
                        'post_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                        'fields'  => [ 'type' => 'object', 'minProperties' => 1 ],
                    ],
                    'required'   => [ 'post_id', 'fields' ],
                ],
                'validate'           => static fn (array $args): ?array => self::field_refusal($args['post_id'] ?? 0, array_keys((array) ($args['fields'] ?? []))),
                'handler'            => function (array $args): array {
                    $post_id = (int) $args['post_id'];
                    foreach ((array) $args['fields'] as $key => $value) {
                        rwmb_set_meta($post_id, (string) $key, $value);
                    }
                    $out = [];
                    foreach (array_keys((array) $args['fields']) as $key) {
                        $out[(string) $key] = rwmb_meta((string) $key, [], $post_id);
                    }
                    return [ 'post_id' => $post_id, 'fields' => $out ];
                },
                'snapshot'           => fn (array $args) => [
                    'object_type' => 'post',
                    'object_id'   => (int) $args['post_id'],
                ],
            ],
        ];
    }

    /**
     * Refusal for field keys a get-fields or update-fields call may not
     * use, or null (wpmcp-pro#342). Meta Box's rwmb_meta() falls back to the
     * raw post meta for a key that is not a registered field, so only the
     * fields registered for the post's type are taken, as the JetEngine and
     * Pods ops take theirs (Plugin_Data_Integration::unknown_keys_refusal()).
     * A registered field stored under a protected key (a leading
     * underscore) needs edit_post on the post, as Meta Box shows it only on
     * the edit screen; a theme layout's code meta is never taken.
     *
     * @param array<mixed> $keys
     * @return array<string, mixed>|null
     */
    private static function field_refusal(mixed $post_id, array $keys): ?array
    {
        $post_id = is_numeric($post_id) ? (int) $post_id : 0;
        $keys    = array_map(static fn ($key): string => is_scalar($key) ? (string) $key : '', $keys);
        $post    = get_post($post_id);
        if (! $post instanceof \WP_Post) {
            return Plugin_Data_Integration::post_refusal($post_id, false);
        }
        $type    = $post->post_type;
        $refusal = Plugin_Data_Integration::unknown_keys_refusal(self::fields_for($type), $keys, $type, 'Meta Box');
        if (null !== $refusal) {
            return $refusal;
        }
        foreach ($keys as $key) {
            if (\WPMCP\Tools\Content\Code_Posts::is_code_meta($type, $key)) {
                return [
                    'code'    => 'protected_field',
                    'message' => sprintf('Field "%s" holds a theme layout\'s code and is not read or written here.', $key),
                    'data'    => [ 'field' => $key ],
                ];
            }
            if (('_' === substr($key, 0, 1) || is_protected_meta($key, 'post')) && ! current_user_can('edit_post', $post_id)) {
                return [
                    'code'    => 'protected_field',
                    'message' => sprintf('Field "%s" is stored under a protected key; reading it needs permission to edit post %d.', $key, $post_id),
                    'data'    => [ 'field' => $key, 'post_id' => $post_id ],
                ];
            }
        }
        return null;
    }

    /**
     * The wpmcp_post_meta_write_refusal callback (wpmcp-pro#363): while the
     * Meta Box write opt-in is off, the generic meta writers refuse a field
     * Meta Box registers for the post's type; its values are plain post meta
     * under the field id. Without Meta Box's registry nothing is refused.
     *
     * @param mixed $refusal A WP_Error from an earlier callback, or null.
     */
    public static function meta_write_refusal(mixed $refusal, string $key, string $post_type, int $post_id = 0): mixed
    {
        if ($refusal instanceof \WP_Error || (bool) apply_filters('wpmcp_enable_metabox_write', false)) {
            return $refusal;
        }

        return Meta_Write_Policy::field_refusal($key, self::fields_for($post_type), 'Meta Box', 'wpmcp_enable_metabox_write', $post_type, $post_id);
    }

    /**
     * The ids of the fields registered for a post type, as keys.
     *
     * @return array<string, true>
     */
    private static function fields_for(string $post_type): array
    {
        $fields = [];
        foreach (self::registry_boxes() as $box) {
            $config = is_object($box) && isset($box->meta_box) ? (array) $box->meta_box : (array) $box;
            $types  = array_map(static fn ($type): string => is_scalar($type) ? (string) $type : '', (array) ($config['post_types'] ?? []));
            if (! in_array($post_type, $types, true)) {
                continue;
            }
            foreach ((array) ($config['fields'] ?? []) as $field) {
                $id = ((array) $field)['id'] ?? '';
                if (is_scalar($id) && '' !== (string) $id) {
                    $fields[ (string) $id ] = true;
                }
            }
        }
        return $fields;
    }

    /** @return array<int,mixed> the registered meta_box objects (empty when the registry is absent). */
    private static function registry_boxes(): array
    {
        if (! function_exists('rwmb_get_registry')) {
            return [];
        }
        $registry = rwmb_get_registry('meta_box');
        if (is_object($registry) && method_exists($registry, 'all')) {
            return array_values((array) $registry->all());
        }
        return [];
    }
}
