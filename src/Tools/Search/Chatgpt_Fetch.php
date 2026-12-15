<?php

declare(strict_types=1);

namespace WPMCP\Tools\Search;

use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The `fetch` tool that pairs with `search` for ChatGPT (wpmcp-pro#240).
 * Shape from OpenAI's MCP docs (https://developers.openai.com/api/docs/mcp):
 * an id in, one object out with id, title, the full text, a url for
 * citation and optional key/value metadata.
 *
 * The permission-time guard already reads `id` as a post id for a content
 * tool (Content_Guard::post_id_keys); the handler checks again with
 * post_object_denial(), so a draft, private row, hidden type or
 * password-protected post the caller may not read is refused here too. A
 * missing post and a plugin-internal or code-carrying type get the same
 * "not found", as get-post answers.
 */
final class Chatgpt_Fetch
{
    /**
     * @param array<string, mixed> $args
     * @return array{id: string, title: string, text: string, url: string, metadata: array<string, string>}
     */
    public function handle(array $args): array
    {
        $raw = is_string($args['id'] ?? null) ? trim($args['id']) : '';
        if ('' === $raw || ! ctype_digit($raw)) {
            throw new \InvalidArgumentException('id must be an id that search returned, e.g. "42".');
        }

        $post = get_post((int) $raw);
        if (! $post instanceof \WP_Post || 'revision' === $post->post_type || ! Content_Guard::is_agent_readable_post_type($post->post_type) || Content_Guard::is_code_store_type($post->post_type) || null !== Code_Posts::content_note($post)) {
            throw new \InvalidArgumentException('Post not found');
        }

        $denial = Content_Guard::post_object_denial($post->ID, 'read');
        if (null !== $denial) {
            throw new \InvalidArgumentException('protected-post' === $denial
                ? 'This post is password protected; its text is only fetched for someone who can edit it.'
                : 'You cannot read this post.');
        }

        return [
            'id'       => (string) $post->ID,
            'title'    => Chatgpt_Search::title($post),
            'text'     => self::text($post),
            'url'      => get_permalink($post),
            'metadata' => [
                'post_type' => $post->post_type,
                'status'    => $post->post_status,
                'published' => $post->post_date_gmt,
                'modified'  => $post->post_modified_gmt,
            ],
        ];
    }

    /** The post's text without markup, shortcodes or block comments. */
    private static function text(\WP_Post $post): string
    {
        $html = strip_shortcodes($post->post_content);
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $html = (string) preg_replace('#</(p|h[1-6]|li|div|section|blockquote|tr|br)>|<br\s*/?>#i', "$0\n", $html);
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
        $text = (string) preg_replace("/[ \t]+/", ' ', $text);
        return trim((string) preg_replace("/\n\s*\n+/", "\n\n", $text));
    }
}
