<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor 'contact-buttons' widget (wpmcp-pro#837). */
return [
    'type' => 'contact-buttons',
    'title' => 'Contact Buttons',
    'category' => 'general',
    'purpose' => 'Floating chat button that opens a contact card (Floating Elements).',
    'keywords' => [
        'chat',
        'contact',
        'floating',
        'whatsapp',
    ],
    'requires' => 'elementor',
    'params' => [
        'top_bar_title' => [
            'type' => 'string',
            'description' => 'Card header name.',
        ],
        'top_bar_subtitle' => [
            'type' => 'string',
            'description' => 'Card header subtitle.',
        ],
        'top_bar_image' => [
            'type' => 'media',
            'description' => 'Card header image ({url, id}).',
        ],
        'message_bubble_name' => [
            'type' => 'string',
            'description' => 'Name shown on the message bubble.',
        ],
        'message_bubble_body' => [
            'type' => 'string',
            'description' => 'Message bubble text.',
        ],
    ],
];
