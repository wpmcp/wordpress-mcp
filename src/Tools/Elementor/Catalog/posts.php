<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'posts' widget (wpmcp-pro#832). */
return [
    'type' => 'posts',
    'title' => 'Posts',
    'category' => 'pro-elements',
    'purpose' => 'Post list or grid from a query (classic or cards skin).',
    'keywords' => [
        'posts',
        'blog',
        'query',
        'grid',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'source' => [
            'type' => 'string',
            'control' => 'posts_post_type',
            'description' => 'Post type to list, by_id or current_query.',
        ],
        'include_ids' => [
            'type' => 'ids',
            'control' => 'posts_posts_ids',
            'description' => 'Exactly these posts (sets source to by_id).',
            'sets' => [
                'posts_post_type' => 'by_id',
            ],
        ],
        'exclude_ids' => [
            'type' => 'ids',
            'control' => 'posts_exclude_ids',
            'description' => 'Posts to leave out.',
            'sets' => [
                'posts_exclude' => [
                    'manual_selection',
                ],
            ],
        ],
        'orderby' => [
            'type' => 'choice',
            'control' => 'posts_orderby',
            'description' => 'Sort field.',
            'enum' => [
                'post_date',
                'post_title',
                'menu_order',
                'modified',
                'comment_count',
                'rand',
            ],
            'default' => 'post_date',
        ],
        'order' => [
            'type' => 'choice',
            'control' => 'posts_order',
            'description' => 'Sort direction.',
            'enum' => [
                'asc',
                'desc',
            ],
            'default' => 'desc',
        ],
    ],
];
