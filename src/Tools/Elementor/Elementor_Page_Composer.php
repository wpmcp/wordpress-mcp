<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\Tools\Compose\Permission_Gated_Composer;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The elementor dialect of build-page. Added to Page_Composers wherever the
 * Elementor tools register, so every site can preview a builder page
 * (dry_run, wpmcp-pro#30); Build_Page gates the write.
 * @api pro
 */
final class Elementor_Page_Composer implements Permission_Gated_Composer
{
    /**
     * The wpmcp_page_composers filter callback.
     *
     * @return array<mixed>
     * @api pro
     */
    public static function add(mixed $composers): array
    {
        $composers              = is_array($composers) ? $composers : [];
        $composers['elementor'] = new self();

        return $composers;
    }

    /**
     * The dialect writes _elementor_data, so it takes the Elementor tools' permission (wpmcp-pro#499).
     *
     * @api pro
     */
    public function required_ability(): string
    {
        return 'wpmcp/update-element';
    }

    /**
     * @param list<array<mixed>> $sections
     * @return array<string, mixed>
     * @api pro
     */
    public function compose(array $sections): array
    {
        return Elementor_Composer::compose($sections);
    }
}
