<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'woocommerce-product-add-to-cart' widget (wpmcp-pro#827). */
return [
    'type' => 'woocommerce-product-add-to-cart',
    'title' => 'Add To Cart',
    'category' => 'woocommerce-elements-single',
    'purpose' => 'Add to cart button of the current product (single product templates).',
    'keywords' => [
        'woocommerce',
        'cart',
        'buy',
        'product',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'layout' => [
            'type' => 'choice',
            'description' => 'Button and quantity layout; empty is inline.',
            'enum' => [
                '',
                'stacked',
                'auto',
            ],
        ],
        'alignment' => [
            'type' => 'choice',
            'description' => 'Button alignment.',
            'enum' => [
                'left',
                'center',
                'right',
                'justify',
            ],
            'responsive' => true,
        ],
        'show_quantity' => [
            'type' => 'bool',
            'description' => 'Show the quantity field.',
            'default' => true,
        ],
    ],
];
