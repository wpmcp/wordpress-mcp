<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'woocommerce-cart' widget (wpmcp-pro#830). */
return [
    'type' => 'woocommerce-cart',
    'title' => 'Cart',
    'category' => 'woocommerce-elements',
    'purpose' => 'WooCommerce cart page: items and totals.',
    'keywords' => [
        'woocommerce',
        'cart',
        'basket',
        'coupon',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'cart_layout' => [
            'type' => 'choice',
            'description' => 'Cart layout.',
            'enum' => [
                'two-column',
                'one-column',
            ],
            'default' => 'two-column',
        ],
        'update_cart_automatically' => [
            'type' => 'bool',
            'description' => 'Update the cart when a quantity changes.',
        ],
        'update_cart_button_text' => [
            'type' => 'string',
            'description' => 'Update cart button text.',
        ],
        'totals_section_title' => [
            'type' => 'string',
            'description' => 'Totals section title.',
        ],
        'checkout_button_text' => [
            'type' => 'string',
            'description' => 'Checkout button text.',
        ],
    ],
];
