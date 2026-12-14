<?php

declare(strict_types=1);

namespace WPMCP\Tools\Compose;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A page composer whose dialect writes what one of WPMCP's own tools
 * writes, so building with it takes that tool's permission as the
 * Registrar decides it (governance switches, capability, connection scope):
 * a site that switched the tool off gets no page in that dialect from
 * build-page either (wpmcp-pro#499).
 * @api pro
 */
interface Permission_Gated_Composer extends Page_Composer
{
    /**
     * The ability (for example wpmcp/some-tool) whose permission this dialect takes.
     *
     * @api pro
     */
    public function required_ability(): string;
}
