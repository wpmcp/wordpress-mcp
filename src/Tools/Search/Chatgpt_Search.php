<?php

declare(strict_types=1);

namespace WPMCP\Tools\Search;

use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The `search` tool ChatGPT's read-and-fetch connector mode and deep
 * research look for (wpmcp-pro#240). Shape from OpenAI's MCP docs
 * (https://developers.openai.com/api/docs/mcp): one query string in, an
 * object with a single `results` key out, each result an id, a title and a
 * canonical url for citation. The id is what `fetch` takes.
 *
 * It runs WordPress's own search over the post types visitors can search,
 * so it answers on a site whose search-content index has never been built.
 * Only rows the caller may read come back: published and private rows are
 * read, and each one passes Content_Guard::can_read_post (core's read_post)
 * or is left out, so a private row reaches only a caller who may read it.
 */
final class Chatgpt_Search
{
    public const LIMIT = 10;
    /** Rows read before the per-row read check; private rows the caller cannot read drop out there. */
    public const MAX_CANDIDATES = 50;

    /**
     * @param array<string, mixed> $args
     * @return array{results: list<array{id: string, title: string, url: string}>}
     */
    public function handle(array $args): array
    {
        $query = is_string($args['query'] ?? null) ? trim($args['query']) : '';
        if ('' === $query) {
            throw new \InvalidArgumentException('A search query is required.');
        }

        $types = [];
        foreach (get_post_types([ 'public' => true, 'exclude_from_search' => false ]) as $type) {
            if (Content_Guard::can_read_post_type($type)) {
                $types[] = $type;
            }
        }
        if ([] === $types) {
            return [ 'results' => [] ];
        }

        $posts = get_posts([
            's'                => $query,
            'post_type'        => $types,
            'post_status'      => [ 'publish', 'private' ],
            'posts_per_page'   => self::MAX_CANDIDATES,
            'suppress_filters' => false,
            'no_found_rows'    => true,
        ]);

        $results = [];
        foreach ($posts as $post) {
            if (! Content_Guard::can_read_post($post->ID)) {
                continue;
            }
            $results[] = [
                'id'    => (string) $post->ID,
                'title' => self::title($post),
                'url'   => get_permalink($post),
            ];
            if (count($results) >= self::LIMIT) {
                break;
            }
        }

        return [ 'results' => $results ];
    }

    /** The plain title, or a placeholder for an untitled row. */
    public static function title(\WP_Post $post): string
    {
        $title = trim(html_entity_decode(wp_strip_all_tags($post->post_title), ENT_QUOTES, 'UTF-8'));
        return '' === $title ? '(no title)' : $title;
    }
}
