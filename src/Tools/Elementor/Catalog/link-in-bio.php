<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor 'link-in-bio' widget (wpmcp-pro#837). */
return [
    'type' => 'link-in-bio',
    'title' => 'Link in Bio',
    'category' => 'link-in-bio',
    'purpose' => 'Single-column profile page: photo, bio, link buttons and social icons.',
    'keywords' => [
        'bio',
        'links',
        'profile',
        'social',
    ],
    'requires' => 'elementor',
    'params' => [
        'identity_image' => [
            'type' => 'media',
            'description' => 'Profile image ({url, id}).',
        ],
        'bio_heading' => [
            'type' => 'string',
            'description' => 'Name or heading.',
        ],
        'bio_title' => [
            'type' => 'string',
            'description' => 'Title line under the heading.',
        ],
        'bio_description' => [
            'type' => 'string',
            'description' => 'Short bio text.',
        ],
        'cta_link' => [
            'type' => 'repeater',
            'description' => 'Link buttons.',
            'fields' => [
                'cta_link_text' => [
                    'type' => 'string',
                    'description' => 'Button text.',
                ],
                'cta_link_type' => [
                    'type' => 'choice',
                    'description' => 'Link kind; Url uses cta_link_url.',
                    'enum' => [
                        'Url',
                        'Email',
                        'Telephone',
                        'WhatsApp',
                    ],
                    'default' => 'Url',
                ],
                'cta_link_url' => [
                    'type' => 'link',
                    'description' => 'Button target ({url}).',
                ],
            ],
        ],
        'icon' => [
            'type' => 'repeater',
            'description' => 'Social icons.',
            'fields' => [
                'icon_platform' => [
                    'type' => 'choice',
                    'description' => 'Network.',
                    'enum' => [
                        'Facebook',
                        'Instagram',
                        'LinkedIn',
                        'Pinterest',
                        'TikTok',
                        'X (Twitter)',
                        'YouTube',
                        'Apple Music',
                    ],
                ],
                'icon_url' => [
                    'type' => 'link',
                    'description' => 'Profile link ({url}).',
                ],
            ],
        ],
    ],
];
