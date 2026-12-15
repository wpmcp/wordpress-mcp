<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether Elementor Pro is running, for the document tools that only it
 * renders: theme-builder templates (headers, footers, singles, archives,
 * loop items, WooCommerce product templates), display conditions, popups and
 * Custom Code snippets.
 *
 * Free Elementor stores those posts but never prints them, so a write on a
 * site without Elementor Pro would report success for something no visitor
 * ever sees. The tools refuse instead, with requires_elementor_pro, the code
 * add-widget answers for a Pro widget. Reads and deletes keep working, so
 * what is already stored can still be inspected and cleaned up.
 * @api pro
 */
final class Elementor_Pro_Requirement
{
    /** @api pro */
    public const ERROR_CODE = 'requires_elementor_pro';

    /** Test-only override of the probe. */
    private static ?bool $active_for_tests = null;

    /** @api pro */
    public static function set_active_for_tests(?bool $active): void
    {
        self::$active_for_tests = $active;
    }

    /**
     * Elementor Pro is loaded and has booted its modules.
     *
     * @api pro
     */
    public static function is_active(): bool
    {
        if (defined('WPMCP_TESTING') && WPMCP_TESTING && null !== self::$active_for_tests) {
            return self::$active_for_tests;
        }

        if (! defined('ELEMENTOR_PRO_VERSION') || ! class_exists('\\ElementorPro\\Plugin', false)) {
            return false;
        }

        $pro = \ElementorPro\Plugin::instance();

        return is_object($pro) && isset($pro->modules_manager);
    }

    /**
     * The refusal, or null when Elementor Pro is active.
     *
     * @param string $what what the call would have made, as a plural noun phrase ("Popups").
     * @api pro
     */
    public static function refusal(string $what): ?\WP_Error
    {
        if (self::is_active()) {
            return null;
        }

        return new \WP_Error(
            self::ERROR_CODE,
            "{$what} need Elementor Pro, which is not active on this site. Without it they are stored but never shown to visitors, so nothing was written."
        );
    }
}
