<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor 'nested-accordion' widget (wpmcp-pro#835). */
return [
    'type' => 'nested-accordion',
    'title' => 'Accordion (nested)',
    'category' => 'layout',
    'purpose' => 'Accordion whose items are containers; add widgets into each item (child ids in the reply).',
    'keywords' => [
        'accordion',
        'nested',
        'faq',
        'collapse',
    ],
    'requires' => 'elementor',
    'params' => [
        'items' => [
            'type' => 'repeater',
            'description' => 'The items; each gets its own content container.',
            'fields' => [
                'item_title' => [
                    'type' => 'string',
                    'description' => 'Item title.',
                ],
            ],
        ],
        'default_state' => [
            'type' => 'choice',
            'description' => 'Initial state.',
            'enum' => [
                'expanded',
                'all_collapsed',
            ],
            'default' => 'expanded',
        ],
        'max_items_expended' => [
            'type' => 'choice',
            'description' => 'How many items can be open at once.',
            'enum' => [
                'one',
                'multiple',
            ],
            'default' => 'one',
        ],
    ],
];
