<?php

declare(strict_types=1);

namespace WPMCP\Prompts;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A plugin a prompt cannot work without. Any one of files() meets the need.
 * @api pro
 */
enum Plugin_Need: string
{
    /** @api pro */
    case Seo          = 'seo';
    /** @api pro */
    case WooCommerce  = 'woocommerce';
    /** @api pro */
    case Multilingual = 'multilingual';

    /**
     * What is missing, in words, while no plugin meets the need.
     *
     * @api pro
     */
    public function label(): string
    {
        return match ($this) {
            self::Seo          => __('an SEO plugin, such as Yoast SEO or Rank Math', 'wpmcp'),
            self::WooCommerce  => 'WooCommerce',
            self::Multilingual => __('Polylang or WPML', 'wpmcp'),
        };
    }

    /**
     * The plugins that meet the need: plugin file => product name. The SEO
     * and language lists are the plugins SEO_Adapter and I18n_Adapter drive.
     *
     * @return non-empty-array<string, string>
     * @api pro
     */
    public function files(): array
    {
        return match ($this) {
            self::Seo => [
                'wordpress-seo/wp-seo.php'                     => 'Yoast SEO',
                'wordpress-seo-premium/wp-seo-premium.php'     => 'Yoast SEO Premium',
                'seo-by-rank-math/rank-math.php'               => 'Rank Math',
                'wp-seopress/seopress.php'                     => 'SEOPress',
                'autodescription/autodescription.php'          => 'The SEO Framework',
                'surerank/surerank.php'                        => 'SureRank',
                'slim-seo/slim-seo.php'                        => 'Slim SEO',
            ],
            self::WooCommerce => ['woocommerce/woocommerce.php' => 'WooCommerce'],
            self::Multilingual => [
                'polylang/polylang.php'                        => 'Polylang',
                'polylang-pro/polylang.php'                    => 'Polylang Pro',
                'sitepress-multilingual-cms/sitepress.php'     => 'WPML',
            ],
        };
    }

    /**
     * The name of the active plugin that meets the need, or null.
     *
     * @api pro
     */
    public function active_plugin(): ?string
    {
        if (! function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ($this->files() as $file => $name) {
            if (is_plugin_active($file)) {
                return $name;
            }
        }

        return null;
    }
}
