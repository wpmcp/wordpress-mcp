<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\MCP\Ability;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Refuses a write aimed at a revision or autosave (wpmcp-pro#1175).
 *
 * WordPress's update_post_meta(), add_post_meta() and delete_post_meta(), and
 * all that is built on them (the featured image, moving to the trash), change
 * the parent when they are given a revision's id. The checks and the undo
 * point would look at the revision while the live post changes.
 *
 * Asked in two places, so no tool has to remember it: the Registrar asks for
 * the posts a call names, before the tool runs, and Safe_Mutation asks for
 * the object of every undo point. Reading a revision, and restoring one onto
 * its post, are not writes to the revision and stay as they were.
 * @api pro
 */
final class Revision_Target
{
    /**
     * The refusal when $post_id is a revision or autosave, or null.
     *
     * @api pro
     */
    public static function refusal(int $post_id): ?\WP_Error
    {
        $parent = $post_id > 0 ? wp_is_post_revision($post_id) : false;
        if (false === $parent) {
            return null;
        }
        $message = $parent > 0
            ? sprintf('Post %1$d is a revision of post %2$d. A change belongs to the post itself, so use post_id %2$d. Nothing was written.', $post_id, $parent)
            : sprintf('Post %d is a revision and its post is gone. Nothing was written.', $post_id);

        return new \WP_Error('post_is_revision', $message, [ 'status' => 400, 'post_id' => $parent ]);
    }

    /**
     * The refusal when a call to a write tool changes a revision, or null.
     *
     * @param array<mixed> $input
     * @api pro
     */
    public static function call_refusal(Ability $ability, array $input): ?\WP_Error
    {
        if ('read' === $ability->operation || $ability->read_only_hint) {
            return null;
        }
        foreach (Content_Guard::changed_post_ids($ability, $input) as $post_id) {
            $refusal = self::refusal($post_id);
            if (null !== $refusal) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Safe_Mutation is about to take an undo point of this object.
     *
     * @throws Post_Write_Refused
     * @api pro
     */
    public static function assert_target(mixed $type, mixed $id): void
    {
        // All in One SEO's row of a post is named "post:<id>".
        if ('aioseo_row' === $type && is_string($id) && str_starts_with($id, 'post:')) {
            $id = substr($id, 5);
        } elseif ('post' !== $type) {
            return;
        }
        $refusal = is_numeric($id) ? self::refusal((int) $id) : null;
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }
    }
}
