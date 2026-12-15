<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'loop-carousel' widget (wpmcp-pro#824). */
return [
    'type' => 'loop-carousel',
    'title' => 'Loop Carousel',
    'category' => 'pro-elements',
    'purpose' => 'Carousel of posts, each drawn with a loop item template.',
    'keywords' => [
        'loop',
        'posts',
        'slider',
        'carousel',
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
        'posts_per_page' => [
            'type' => 'integer',
            'description' => 'Number of slides.',
            'default' => 6,
        ],
        'slides_to_show' => [
            'type' => 'choice',
            'description' => 'Slides visible at once.',
            'enum' => [
                '1',
                '2',
                '3',
                '4',
                '5',
                '6',
                '7',
                '8',
            ],
            'responsive' => true,
        ],
        'autoplay' => [
            'type' => 'bool',
            'description' => 'Advance slides automatically.',
            'default' => true,
        ],
    ],
];
