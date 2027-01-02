<?php

declare(strict_types=1);

namespace WPMCP\Tools\Bridge;

use WPMCP\Safety\Conflict_State;
use WPMCP\Safety\Post_Write_Refused;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Stops another plugin's ability from changing a live post when the call gave
 * it the id of one of the post's revisions (wpmcp-pro#1179).
 *
 * WordPress's update_post_meta(), add_post_meta() and delete_post_meta()
 * write to the parent when they are given a revision's id (Revision_Target).
 * For WPMCP's own tools the id is refused before the tool runs. The bridge
 * cannot do that: in another plugin "post_id" may be a forum post in a table
 * of its own, and its number may also be a revision's. So the call runs, and
 * is stopped when it is about to write meta of the very post whose revision it
 * was given. Three things leave the write alone, because each says the ability
 * means that post:
 *
 *  - the arguments name the post as well;
 *  - it saved the post under its own id first, as restoring a revision does;
 *  - the key is editor or cache bookkeeping (Conflict_State::is_volatile()).
 *
 * Only keys that say "post" or "page" are read. A bare id, object_id or the
 * like may be a term or an order, and an ability that changes the posts of a
 * term could then be stopped for a number that only looks the same. A
 * revision passed that way is not caught.
 */
final class Revision_Watch
{
    /** Argument keys that name a post, in lower case without _ and -. */
    private const POST_KEYS = [ 'postid', 'postids', 'pageid', 'pageids' ];

    private const META_HOOKS = [ 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ];

    /** @var array<int, int> live post => the revision of it the call named */
    private array $revisions = [];

    private ?\WP_Error $refusal = null;

    private readonly int $blog_id;

    /** @param array<array-key, mixed> $arguments the arguments of the bridged call */
    public function __construct(array $arguments)
    {
        $this->blog_id = get_current_blog_id();
        foreach (self::post_ids($arguments) as $id) {
            $parent = wp_is_post_revision($id);
            if (is_int($parent) && $parent > 0) {
                $this->revisions[ $parent ] = $id;
            }
        }
        if ([] !== $this->revisions) {
            array_walk_recursive($arguments, function (mixed $value): void {
                if (is_numeric($value)) {
                    unset($this->revisions[ (int) $value ]);
                }
            });
        }
    }

    /**
     * What $call returns, or the refusal when it was stopped, also when the
     * ability caught the stop and reported success.
     *
     * @param callable(): mixed $call
     */
    public function run(callable $call): mixed
    {
        if ([] === $this->revisions) {
            return $call();
        }

        $on_meta = function (mixed $done, mixed $post_id, mixed $key): mixed {
            $this->assert_writable($post_id, $key);
            return $done;
        };
        $on_save = function (mixed $empty, mixed $post): mixed {
            $id = is_array($post) ? $post['ID'] ?? 0 : 0;
            if (is_numeric($id) && get_current_blog_id() === $this->blog_id) {
                unset($this->revisions[ (int) $id ]);
            }
            return $empty;
        };
        foreach (self::META_HOOKS as $hook) {
            add_filter($hook, $on_meta, PHP_INT_MIN, 3);
        }
        add_filter('wp_insert_post_empty_content', $on_save, PHP_INT_MIN, 2);
        try {
            $result = $call();
        } catch (\Throwable $e) {
            if (null === $this->refusal) {
                throw $e;
            }
            $result = null;
        } finally {
            foreach (self::META_HOOKS as $hook) {
                remove_filter($hook, $on_meta, PHP_INT_MIN);
            }
            remove_filter('wp_insert_post_empty_content', $on_save, PHP_INT_MIN);
        }

        return $this->refusal ?? $result;
    }

    /** @throws Post_Write_Refused */
    private function assert_writable(mixed $post_id, mixed $key): void
    {
        $revision = is_numeric($post_id) ? $this->revisions[ (int) $post_id ] ?? null : null;
        if (null === $revision || get_current_blog_id() !== $this->blog_id || ! is_string($key) || Conflict_State::is_volatile($key)) {
            return;
        }
        $this->refusal = new \WP_Error(
            'post_is_revision',
            sprintf('Post %1$d is a revision of post %2$d, and this ability was about to change post %2$d instead. It was stopped there; anything it did before that stays. To change the post, use post id %2$d.', $revision, (int) $post_id),
            [ 'status' => 400, 'post_id' => (int) $post_id ]
        );

        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
        throw new Post_Write_Refused($this->refusal);
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @return list<int>
     */
    private static function post_ids(array $arguments): array
    {
        $ids = [];
        foreach ($arguments as $key => $value) {
            if (in_array(strtolower(str_replace([ '_', '-' ], '', (string) $key)), self::POST_KEYS, true)) {
                foreach ((array) $value as $id) {
                    if (is_numeric($id)) {
                        $ids[] = (int) $id;
                    }
                }
            } elseif (is_array($value)) {
                $ids = array_merge($ids, self::post_ids($value));
            }
        }

        return $ids;
    }
}
