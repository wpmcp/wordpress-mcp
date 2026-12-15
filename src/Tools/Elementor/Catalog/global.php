<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for an Elementor Pro global widget instance (wpmcp-pro#839). */
return [
    'type' => 'global',
    'title' => 'Global Widget',
    'category' => 'pro-elements',
    'purpose' => 'Instance of a saved global widget; edits to the global widget show everywhere.',
    'keywords' => [
        'global',
        'reusable',
        'saved',
        'template',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'template_id' => [
            'type' => 'integer',
            'description' => 'Id of a saved global widget (library template type widget).',
            'required' => true,
            'template_type' => 'widget',
            'element' => 'templateID',
        ],
    ],
];
