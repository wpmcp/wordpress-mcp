<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor 'floating-bars-var-1' widget (wpmcp-pro#837). */
return [
    'type' => 'floating-bars-var-1',
    'title' => 'Floating Bar',
    'category' => 'general',
    'purpose' => 'Announcement bar with a call to action button (Floating Elements).',
    'keywords' => [
        'announcement',
        'bar',
        'banner',
        'floating',
    ],
    'requires' => 'elementor',
    'params' => [
        'announcement_text' => [
            'type' => 'string',
            'description' => 'Announcement text.',
        ],
        'cta_text' => [
            'type' => 'string',
            'description' => 'Button text.',
        ],
        'cta_link' => [
            'type' => 'link',
            'description' => 'Button target ({url}).',
        ],
        'floating_bar_close_switch' => [
            'type' => 'bool',
            'description' => 'Show a close button.',
        ],
    ],
];
