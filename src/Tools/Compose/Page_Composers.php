<?php

declare(strict_types=1);

namespace WPMCP\Tools\Compose;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The composers build-page can use, keyed by dialect. The free build knows
 * no dialect beyond gutenberg (Block_Composer, called directly); an edition
 * adds the others through the filter.
 * @api pro
 */
final class Page_Composers
{
    /** @api pro */
    public const FILTER = 'wpmcp_page_composers';

    /**
     * @param array<string, Page_Composer> $composers
     *
     * @api pro
     */
    public function __construct(private readonly array $composers)
    {
    }

    /** @api pro */
    public static function from_hooks(): self
    {
        $value = apply_filters('wpmcp_page_composers', []);
        $composers = [];
        if (is_array($value)) {
            foreach ($value as $dialect => $composer) {
                if (is_string($dialect) && $composer instanceof Page_Composer) {
                    $composers[ $dialect ] = $composer;
                }
            }
        }

        return new self($composers);
    }

    /** @api pro */
    public function for_dialect(string $dialect): ?Page_Composer
    {
        return $this->composers[ $dialect ] ?? null;
    }
}
