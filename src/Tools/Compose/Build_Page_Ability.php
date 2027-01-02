<?php

declare(strict_types=1);

namespace WPMCP\Tools\Compose;

use WPMCP\MCP\Ability;
use WPMCP\Safety\Post_Write_Refused;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The seam an add-on uses to give build-page one more input (wpmcp-pro#900),
 * so a feature that builds pages needs no tool of its own on the tool list.
 * Without a callback the ability is registered as Plugin.php declares it.
 *
 * A callback of FILTER returns an Ability with the same name, tier,
 * capability and handler; anything else is ignored, so the seam can add an
 * input but never relabel the tool or lower what it takes to call it. A call
 * that carries the added input is answered by CALL_FILTER, before
 * Build_Page::handle() reads the spec.
 * @api pro
 */
final class Build_Page_Ability
{
    /** @api pro */
    public const FILTER = 'wpmcp_build_page_ability';

    /** Answers a call with a template input: null (build from the spec), a result or a WP_Error. */
    public const CALL_FILTER = 'wpmcp_build_page_template_call';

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
            && $extended->operation === $ability->operation
            && $extended->handler === $ability->handler;

        return $same ? $extended : $ability;
    }

    /**
     * What an add-on answers to a call with a template input, or null when
     * there is none and the page is built from the spec.
     *
     * @param array<mixed> $args
     * @return array<mixed>|null
     * @throws Post_Write_Refused when the add-on refuses
     */
    public static function answer(array $args): ?array
    {
        $answer = array_key_exists('template', $args) ? apply_filters('wpmcp_build_page_template_call', null, $args) : null;

        if (is_wp_error($answer)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- carries a WP_Error, not output.
            throw new Post_Write_Refused($answer);
        }

        return is_array($answer) ? $answer : null;
    }
}
