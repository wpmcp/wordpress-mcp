<?php

declare(strict_types=1);

namespace WPMCP\Tools\Compose;

use WPMCP\MCP\Ability;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The seam an add-on uses to give build-page one more input (wpmcp-pro#900),
 * so a feature that builds pages needs no tool of its own on the tool list.
 * Without a callback the ability is registered as Plugin.php declares it.
 *
 * A callback returns an Ability with the same name, tier and capability;
 * anything else is ignored, so the seam can add an input but never relabel
 * the tool or lower what it takes to call it.
 * @api pro
 */
final class Build_Page_Ability
{
    /** @api pro */
    public const FILTER = 'wpmcp_build_page_ability';

    public static function extended(Ability $ability): Ability
    {
        $extended = apply_filters('wpmcp_build_page_ability', clone $ability);
        if (! $extended instanceof Ability) {
            return $ability;
        }
        $same = $extended->name === $ability->name
            && $extended->tier === $ability->tier
            && $extended->capability === $ability->capability
            && $extended->domain === $ability->domain
            && $extended->operation === $ability->operation;

        return $same ? $extended : $ability;
    }
}
