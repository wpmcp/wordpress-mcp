<?php

namespace WPMCP\Tools\Meta;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Set a single meta key/value on a post. Refuses protected meta keys (a
 * leading underscore, or is_protected_meta()) unless the site owner opened
 * the key for writing (Protected_Meta_Access), via the same Content_Guard
 * check the Content tools already use for create/update-post meta writes,
 * so the refusal rule stays in one place.
 *
 * The write is ordinary postmeta, so it routes through Safe_Mutation with
 * the existing object_type 'post': the post snapshot already captures the
 * full postmeta map before the mutation, and a rollback-operation restores
 * it exactly, through the same engine that already covers posts. No
 * meta-specific snapshot logic is needed.
 */
class Set_Post_Meta
{
    public function __construct(
        private readonly Builder_Meta_Keys $builder_keys = new Builder_Meta_Keys(),
        private readonly Kses_Safety $kses = new Kses_Safety()
    ) {
    }

    public function handle(array $args): array
    {
        $post_id = (int) ($args['post_id'] ?? 0);
        $post    = $post_id ? get_post($post_id) : null;
        if (! $post) {
            throw new \InvalidArgumentException('Post not found');
        }
        // update_post_meta() stores a revision's meta on its parent, past every
        // check below and outside the undo point.
        $parent = wp_is_post_revision($post);
        if (false !== $parent) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- post ids, integers.
            throw new \InvalidArgumentException(sprintf('Post %d is a revision of post %d. Meta belongs to the post itself, so use post_id %d. Nothing was written.', $post_id, $parent, $parent));
        }
        Content_Guard::assert_not_code_store($post);

        if (! isset($args['key']) || '' === (string) $args['key']) {
            throw new \InvalidArgumentException('A meta key is required.');
        }
        $key   = (string) $args['key'];
        $value = $args['value'] ?? '';

        $guard  = Content_Guard::check_meta([$key => $value]);
        $opened = true !== $guard && Protected_Meta_Access::is_protected($key) && null === Protected_Meta_Access::never_allowed($key, $post->post_type);
        if ($opened && ! Protected_Meta_Access::can_write($key, $post->post_type)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused(Protected_Meta_Access::refusal($key, $post->post_type, Protected_Meta_Access::WRITE, $post_id));
        }
        if (true !== $guard && ! $opened) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content_Guard escapes the key it interpolates; the rest of the message is plugin literal.
            throw new \InvalidArgumentException($guard);
        }
        Code_Posts::assert_meta_writable((string) $post->post_type, [$key], $post_id);
        $this->builder_keys->assert_writable([$key], $post_id);
        // A key an integration gates behind its own opt-in (JetEngine field
        // values, wpmcp-pro#330) is refused here too.
        Meta_Write_Policy::assert_writable([$key], $post->post_type, $post_id);
        // A string that is serialized data is unserialized when the row is read.
        $stored  = get_post_meta($post_id, wp_unslash($key), true);
        $refusal = $this->kses->serialized_refusal([$stored, maybe_serialize($stored)], $value, 'meta value');
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }

        if (is_array($value)) {
            $this->kses->assert_values([ $stored, self::keys($stored) ], [ $value, self::keys($value) ], 'meta value');
        }
        $sent = $value;
        if ($opened) {
            $value = Protected_Meta_Access::prepare($value, $key, $post);
        }

        $out = Safe_Mutation::run(
            [
                'object_type' => 'post',
                'object_id'   => $post_id,
                'session_id'  => (string) ($args['session_id'] ?? 'default'),
                'tool_name'   => 'set-post-meta',
                'args'        => $args,
            ],
            function () use ($post_id, $key, $value): void {
                update_post_meta($post_id, $key, wp_slash($value));
            }
        );

        $now = get_post_meta($post_id, $key, true);

        return [
            'post_id'      => $post_id,
            'key'          => $key,
            'value'        => $opened ? Secret_Options::mask_option($key, $now) : $now,
            'operation_id' => $out['operation_id'],
            'recoverable'  => true,
        ] + ($opened && $value !== $sent ? [
            'adjusted' => true,
            'note'     => 'The stored value differs from the one sent: it was converted or cleaned by the owning plugin\'s own rules. Compare "value" with what you meant to save.',
        ] : []);
    }

    /**
     * Every array key of a value, as text: markup can hide there too.
     *
     * @return list<string>
     */
    private static function keys(mixed $value): array
    {
        $keys = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            array_push($keys, (string) $key, ...self::keys($item));
        }

        return $keys;
    }
}
