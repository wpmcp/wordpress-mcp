<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/** The sections of the Prompts screen, in the order they are shown. */
enum Prompt_Group: string
{
    case Pages        = 'pages';
    case Content      = 'content';
    case Store        = 'store';
    case Translation  = 'translation';
    case Health       = 'health';

    public function label(): string
    {
        return match ($this) {
            self::Pages       => __('Business pages', 'wpmcp'),
            self::Content     => __('Site tasks: SEO and content', 'wpmcp'),
            self::Store       => __('Site tasks: WooCommerce', 'wpmcp'),
            self::Translation => __('Site tasks: translation and images', 'wpmcp'),
            self::Health      => __('Site tasks: security and site health', 'wpmcp'),
        };
    }
}
