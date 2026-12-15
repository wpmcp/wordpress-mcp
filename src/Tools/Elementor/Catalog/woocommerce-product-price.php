<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'woocommerce-product-price' widget (wpmcp-pro#829). */
return [
    'type' => 'woocommerce-product-price',
    'title' => 'Product Price',
    'category' => 'woocommerce-elements-single',
    'purpose' => 'Price of the current product (single product templates).',
    'keywords' => [
        'woocommerce',
        'price',
        'product',
        'sale',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'price_block' => [
            'type' => 'bool',
            'description' => 'Show the sale price on its own line.',
            'on' => 'yes',
        ],
    ],
];
