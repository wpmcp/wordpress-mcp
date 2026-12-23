<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'woocommerce-products' widget (wpmcp-pro#826). */
return [
    'type' => 'woocommerce-products',
    'title' => 'Products',
    'category' => 'woocommerce-elements',
    'purpose' => 'WooCommerce product grid from a query.',
    'keywords' => [
        'woocommerce',
        'shop',
        'products',
        'grid',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'columns' => [
            'type' => 'integer',
            'description' => 'Columns, 1 to 12.',
            'min' => 1,
            'max' => 12,
            'responsive' => true,
        ],
        'rows' => [
            'type' => 'integer',
            'description' => 'Rows, 1 to 20.',
            'min' => 1,
            'max' => 20,
        ],
        'paginate' => [
            'type' => 'bool',
            'description' => 'Show pagination.',
        ],
        'allow_order' => [
            'type' => 'bool',
            'description' => 'Show the sorting dropdown (with pagination).',
        ],
        'show_result_count' => [
            'type' => 'bool',
            'description' => 'Show the result count (with pagination).',
        ],
        'source' => [
            'type' => 'choice',
            'control' => 'query_post_type',
            'description' => 'Which products: all, on sale, featured or the current query.',
            'enum' => [
                'product',
                'sale',
                'featured',
                'current_query',
            ],
            'default' => 'product',
        ],
    ],
];
