<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Lets a whole-content write prove that the post still holds what the caller
 * read, so it cannot replace a save made in between (wordpress-mcp#1934).
 * Optional: a call without expected_hash writes as before. The hash is the one
 * parse-blocks returns.
 */
final class Content_Freshness
{
    public static function hash(\WP_Post $post): string
    {
        return hash('sha256', $post->post_content);
    }

    /**
     * @param array<array-key,mixed> $args The tool's arguments.
     * @throws \InvalidArgumentException When expected_hash was sent and the content has changed.
     */
    public static function assert_unchanged(\WP_Post $post, array $args): void
    {
        $expected = $args['expected_hash'] ?? null;
        if (null === $expected || '' === $expected) {
            return;
        }
        if (! is_string($expected) || ! hash_equals(self::hash($post), $expected)) {
            throw new \InvalidArgumentException(
                'Stale expected_hash: the content has changed since it was read, and this write would replace that change. '
                . 'Nothing was changed. Read the post again and retry with its content_hash.'
            );
        }
    }
}
