<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'loop-grid' widget (wpmcp-pro#823). */
return [
    'type' => 'loop-grid',
    'title' => 'Loop Grid',
    'category' => 'pro-elements',
    'purpose' => 'Grid of posts, each drawn with a loop item template.',
    'keywords' => [
        'loop',
        'posts',
        'listing',
        'archive',
        'query',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'template_id' => [
            'type' => 'integer',
            'description' => 'Id of a published loop-item template (create-theme-template type loop-item).',
            'required' => true,
            'template_type' => 'loop-item',
        ],
        'columns' => [
            'type' => 'integer',
            'description' => 'Columns, 1 to 12.',
            'min' => 1,
            'max' => 12,
            'responsive' => true,
        ],
        'posts_per_page' => [
            'type' => 'integer',
            'description' => 'Items per page.',
            'default' => 6,
        ],
    ],
];
