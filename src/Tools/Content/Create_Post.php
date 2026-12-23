<?php

namespace WPMCP\Tools\Content;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Post_Creation_Snapshot;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Meta\Meta_Write_Policy;

if (! defined('ABSPATH')) {
    exit;
}

class Create_Post
{
    private const VALID_STATUSES = ['draft', 'publish', 'pending', 'private', 'future'];

    public function __construct(
        private readonly Kses_Safety $kses = new Kses_Safety(),
        private readonly Builder_Meta_Keys $builder_keys = new Builder_Meta_Keys()
    ) {
    }

    /**
     * NOT routed through Safe_Mutation, which captures an object's state
     * BEFORE a write: a brand new post has no prior state to capture. The
     * creation is still recorded (issue #192): once the post exists, a
     * 'post_create' row is written to the snapshot ledger under the caller's
     * session_id (Post_Creation_Snapshot). That row is what lets a change set
     * derived from the session list this post, and what rollback-operation
     * and rollback-session undo. Undoing it moves the post to the trash, so
     * the rollback is itself reversible with restore-post; nothing is
     * permanently deleted.
     */
    public function handle(array $args): array
    {
        $post_type = sanitize_key((string) ($args['post_type'] ?? 'post'));
        if ('' === $post_type) {
            $post_type = 'post';
        }
        if (! Content_Guard::is_writable_post_type($post_type)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- store_refusal() returns a plugin literal; the fallback escapes the type.
            throw new \InvalidArgumentException(Content_Guard::store_refusal($post_type) ?? sprintf('"%s" is not a writable post type.', esc_html($post_type)));
        }

        $status = sanitize_key((string) ($args['status'] ?? 'draft'));
        if (! in_array($status, self::VALID_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid status.');
        }

        if (isset($args['meta']) && is_array($args['meta'])) {
            $guard = Content_Guard::check_meta($args['meta']);
            if (true !== $guard) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content_Guard escapes the key it interpolates; the rest of the message is plugin literal.
                throw new \InvalidArgumentException($guard);
            }
            Code_Posts::assert_meta_writable($post_type, array_map('strval', array_keys($args['meta'])));
            $this->builder_keys->assert_writable(array_map('strval', array_keys($args['meta'])));
            Meta_Write_Policy::assert_writable(array_map('strval', array_keys($args['meta'])), $post_type);
            foreach ($args['meta'] as $value) {
                // A string that is serialized data is unserialized when the row is read.
                $refusal = $this->kses->serialized_refusal(null, $value, 'meta value');
                if (null !== $refusal) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                    throw new Post_Write_Refused($refusal);
                }
            }
        }

        Post_Status_Guard::assert($post_type, $status, true);
        Post_Status_Guard::assert_schedulable($status);

        $postarr = [
            'post_type'    => $post_type,
            'post_status'  => $status,
            'post_title'   => sanitize_text_field((string) ($args['title'] ?? '')),
            'post_content' => (string) ($args['content'] ?? ''),
            'post_excerpt' => (string) ($args['excerpt'] ?? ''),
        ];
        if (! empty($args['slug'])) {
            $postarr['post_name'] = sanitize_title((string) $args['slug']);
        }
        if (isset($args['parent'])) {
            $postarr['post_parent'] = (int) $args['parent'];
        }

        // wp_insert_post() and update_post_meta() unslash; slash so backslashes survive.
        // What kses will remove for this user is reported (#1243).
        $sanitized = $this->kses->sanitization(0, $postarr['post_content']);

        $post_id = wp_insert_post(wp_slash($postarr), true);
        if (is_wp_error($post_id)) {
            throw new \InvalidArgumentException(esc_html($post_id->get_error_message()));
        }
        $post_id = (int) $post_id;

        if (isset($args['terms']) && is_array($args['terms'])) {
            foreach ($args['terms'] as $taxonomy => $terms) {
                wp_set_object_terms($post_id, array_values((array) $terms), sanitize_key((string) $taxonomy), false);
            }
        }
        if (isset($args['meta']) && is_array($args['meta'])) {
            foreach ($args['meta'] as $key => $value) {
                update_post_meta($post_id, sanitize_key((string) $key), wp_slash($value));
            }
        }

        $operation_id = Post_Creation_Snapshot::record('create-post', [$post_id], $args, (string) ($args['session_id'] ?? 'default'));

        return [
            'post_id'      => $post_id,
            'status'       => $status,
            'permalink'    => (string) get_permalink($post_id),
            'operation_id' => $operation_id,
        ] + $sanitized;
    }
}
