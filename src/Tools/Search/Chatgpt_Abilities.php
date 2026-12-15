<?php

declare(strict_types=1);

namespace WPMCP\Tools\Search;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Registrar;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Registers ChatGPT's `search` and `fetch` (wpmcp-pro#240), both free and
 * read-only, at the content read bar (edit_posts) like search-content.
 * Tool_Exposure::UNPREFIXED_TOOL_NAMES advertises them without the wpmcp-
 * prefix: ChatGPT's read-and-fetch mode and deep research look for those
 * exact names. The woocommerce flavors drop them with the search group.
 */
final class Chatgpt_Abilities
{
    public static function register(Registrar $registrar): void
    {
        $registrar->register(new Ability(
            'wpmcp/search',
            'free',
            'Search site content by keyword. Returns results of id, title and url; pass an id to fetch for the full text',
            [
                'type'       => 'object',
                'properties' => [ 'query' => [ 'type' => 'string' ] ],
                'required'   => [ 'query' ],
            ],
            [new Chatgpt_Search(), 'handle'],
            'edit_posts',
            'content',
            'read'
        ));

        $registrar->register(new Ability(
            'wpmcp/fetch',
            'free',
            'Fetch one item by the id search returned: id, title, full text, url and metadata',
            [
                'type'       => 'object',
                'properties' => [ 'id' => [ 'type' => 'string' ] ],
                'required'   => [ 'id' ],
            ],
            [new Chatgpt_Fetch(), 'handle'],
            'edit_posts',
            'content',
            'read'
        ));
    }
}
