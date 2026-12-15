<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** Curated catalog definition for the Elementor Pro 'woocommerce-checkout-page' widget (wpmcp-pro#831). */
return [
    'type' => 'woocommerce-checkout-page',
    'title' => 'Checkout',
    'category' => 'woocommerce-elements',
    'purpose' => 'WooCommerce checkout page: billing, shipping, order summary and payment.',
    'keywords' => [
        'woocommerce',
        'checkout',
        'payment',
        'order',
    ],
    'requires' => 'elementor-pro',
    'params' => [
        'checkout_layout' => [
            'type' => 'choice',
            'description' => 'Checkout layout.',
            'enum' => [
                'two-column',
                'one-column',
            ],
            'default' => 'two-column',
        ],
        'billing_details_section_title' => [
            'type' => 'string',
            'description' => 'Billing details section title.',
        ],
        'order_summary_section_title' => [
            'type' => 'string',
            'description' => 'Order summary section title.',
        ],
    ],
];
