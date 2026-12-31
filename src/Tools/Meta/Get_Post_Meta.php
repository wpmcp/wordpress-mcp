<?php

namespace WPMCP\Tools\Meta;

use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only: return a post's meta, either the full map or a single key.
 * Protected meta (a leading underscore, or is_protected_meta()) is skipped
 * unless the site owner opened the key (Protected_Meta_Access), matching the same rule Get_Post already applies to its own meta
 * map: this is a generic, agent-facing tool, so internal/plugin-private
 * postmeta (caches, Elementor data, etc.) should not leak through it. Reads
 * have nothing to roll back, so this never touches Safe_Mutation.
 */
class Get_Post_Meta
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        $post_id = (int) ($args['post_id'] ?? 0);
        $post    = $post_id ? get_post($post_id) : null;
        if (! $post || ! Content_Guard::is_agent_readable_post_type((string) $post->post_type)) {
            throw new \InvalidArgumentException('Post not found');
        }

        $key = isset($args['key']) ? (string) $args['key'] : null;
        // A caller who cannot edit the post sees only show_in_rest meta.
        $readable = Content_Guard::readable_meta_keys($post);

        if (null !== $key) {
            $meta = [];
            // Who may edit the post is told how a person opens a hidden field.
            if (null === $readable && Protected_Meta_Access::is_protected($key)) {
                if (! Protected_Meta_Access::can_read($key, $post->post_type)) {
                    return Protected_Meta_Access::refusal($key, $post->post_type, Protected_Meta_Access::READ, $post_id);
                }
                if (! Protected_Meta_Access::caller_may_read()) {
                    return Protected_Meta_Access::account_refusal(Protected_Meta_Access::READ);
                }
                return ['post_id' => $post_id, 'meta' => [ $key => Secret_Options::mask_option($key, get_post_meta($post_id, $key, true)) ]];
            }
            if (! $this->is_protected($key) && ! Code_Posts::is_code_meta($post->post_type, $key) && (null === $readable || isset($readable[ $key ]))) {
                $meta[ $key ] = get_post_meta($post_id, $key, true);
            }
            return ['post_id' => $post_id, 'meta' => $meta];
        }

        $meta_raw = get_post_meta($post_id);
        $meta     = [];
        $hidden   = [];
        foreach ((array) $meta_raw as $meta_key => $values) {
            if (null === $readable && $this->is_protected((string) $meta_key)) {
                if (! Protected_Meta_Access::can_read((string) $meta_key, $post->post_type)) {
                    $hidden[] = (string) $meta_key;
                    continue;
                }
                if (! Protected_Meta_Access::caller_may_read()) {
                    continue;
                }
                $values            = array_map(static fn ($value) => Secret_Options::mask_option((string) $meta_key, maybe_unserialize(is_string($value) ? $value : '')), is_array($values) ? $values : []);
                $meta[ $meta_key ] = 1 === count($values) ? $values[0] : $values;
                continue;
            }
            if ($this->is_protected((string) $meta_key) || Code_Posts::is_code_meta((string) $post->post_type, (string) $meta_key)) {
                continue;
            }
            if (null !== $readable && ! isset($readable[ (string) $meta_key ])) {
                continue;
            }
            $meta[ $meta_key ] = 1 === count($values) ? maybe_unserialize($values[0]) : array_map('maybe_unserialize', $values);
        }

        $out    = ['post_id' => $post_id, 'meta' => $meta];
        $hidden = Protected_Meta_Access::nameable($hidden, $post->post_type);
        if ([] !== $hidden) {
            $out['hidden_fields']      = $hidden;
            $out['hidden_fields_note'] = Protected_Meta_Access::hidden_note();
        }

        return $out;
    }

    private function is_protected(string $key): bool
    {
        return Protected_Meta_Access::is_protected($key);
    }
}
