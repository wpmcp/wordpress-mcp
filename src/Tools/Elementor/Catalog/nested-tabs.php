<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor 'nested-tabs' widget (wpmcp-pro#835). */
return [
    'type' => 'nested-tabs',
    'title' => 'Tabs (nested)',
    'category' => 'layout',
    'purpose' => 'Tabs whose panes are containers; add widgets into each pane (child ids in the reply).',
    'keywords' => [
        'tabs',
        'nested',
        'panes',
        'toggle',
    ],
    'requires' => 'elementor',
    'params' => [
        'tabs' => [
            'type' => 'repeater',
            'description' => 'The tabs; each gets its own pane container.',
            'fields' => [
                'tab_title' => [
                    'type' => 'string',
                    'description' => 'Tab title.',
                ],
            ],
        ],
    ],
];
