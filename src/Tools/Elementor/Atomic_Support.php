<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one answer to "can this site render Elementor atomic (v4) elements?".
 *
 * Elementor 4.x ships the atomic-widgets code everywhere, but Elementor only
 * loads it when its `e_atomic_elements` feature is active, and that feature
 * defaults to on only for sites first installed on Elementor 4.0 or later. A
 * site upgraded from 3.x keeps it off until the owner opts in from
 * Elementor > Settings > Atomic Editor. With it off no atomic element type is
 * registered, global classes and global variables do not boot, and anything
 * written in the atomic format is stored but never rendered.
 *
 * So the version number is never the test: Elementor's experiments manager is.
 * Atomic element detection, the atomic write tools, global classes and global
 * variables all ask here, so they cannot disagree.
 * @api pro
 */
final class Atomic_Support
{
    /**
     * Elementor's feature flag for atomic elements (Atomic_Widgets Module::EXPERIMENT_NAME).
     *
     * @api pro
     */
    public const EXPERIMENT = 'e_atomic_elements';

    /**
     * Where Elementor 4.x lets the owner turn atomic elements on.
     *
     * @api pro
     */
    public const HOW_TO_ENABLE = 'Turn it on in WP Admin > Elementor > Settings > Atomic Editor tab > Activate, then try again.';

    /**
     * What an Elementor 3.x site needs first (it has no atomic switch).
     *
     * @api pro
     */
    public const HOW_TO_UPGRADE = 'Update Elementor to 4.0 or later, then turn atomic elements on in WP Admin > Elementor > Settings > Atomic Editor tab > Activate.';

    /**
     * What a site without Elementor needs first.
     *
     * @api pro
     */
    public const HOW_TO_INSTALL = 'Install and activate Elementor 4.0 or later, with atomic elements on.';

    /** Test-only override (see set_active_for_tests). */
    private static ?bool $active_for_tests = null;

    /**
     * Force the answer for a test, or null to ask Elementor again. Honoured
     * only under WPMCP_TESTING, so it can never become a site override.
     * @api pro
     */
    public static function set_active_for_tests(?bool $active): void
    {
        self::$active_for_tests = $active;
    }

    /** Whether the atomic write tools survived registration; null before it ran. */
    private static ?bool $tools_registered = null;

    /**
     * Record what the registration pass decided about the atomic write
     * tools (wpmcp-pro#30): the edition that registers them reports it here,
     * so detect-elementor-version, a free read, can say why they are absent.
     * @api pro
     */
    public static function note_tools_registered(?bool $registered): void
    {
        self::$tools_registered = $registered;
    }

    /**
     * Whether the atomic write tools are on the live tool list, as the
     * registration pass recorded it; null when nothing recorded it (no pass
     * yet, or an install without the edition that provides them).
     * @api pro
     */
    public static function tools_registered(): ?bool
    {
        return self::$tools_registered;
    }

    /**
     * Whether Elementor will render atomic elements on this site right now.
     *
     * @api pro
     */
    public static function is_active(): bool
    {
        if (defined('WPMCP_TESTING') && WPMCP_TESTING && null !== self::$active_for_tests) {
            return self::$active_for_tests;
        }

        if ('' === self::elementor_version() || ! class_exists('\\Elementor\\Plugin')) {
            return false;
        }

        try {
            $elementor = \Elementor\Plugin::$instance;
            if (! is_object($elementor)) {
                return false;
            }

            $experiments = $elementor->experiments ?? null;
            $registered = is_object($experiments)
                && is_callable([$experiments, 'get_features'])
                && is_callable([$experiments, 'is_feature_active'])
                && call_user_func([$experiments, 'get_features'], self::EXPERIMENT);

            if ($registered) {
                return (bool) call_user_func([$experiments, 'is_feature_active'], self::EXPERIMENT);
            }

            // An Elementor that never registered the feature (a 3.x build that
            // shipped atomic widgets under another switch, or none): the module
            // being loaded this request is the only reliable signal left.
            $modules = $elementor->modules_manager ?? null;

            return is_object($modules)
                && is_callable([$modules, 'get_modules'])
                && null !== call_user_func([$modules, 'get_modules'], 'atomic-widgets');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether Elementor 4.0+ is installed but its atomic elements are off,
     * the case where telling the owner how to turn them on is the fix.
     * @api pro
     */
    public static function is_switched_off(): bool
    {
        $version = self::elementor_version();

        return '' !== $version && version_compare($version, '4.0.0', '>=') && ! self::is_active();
    }

    /**
     * Why $what cannot be used on this site, for a refusal message: names how
     * to turn atomic elements on when that is the fix, and the installed
     * Elementor otherwise.
     * @api pro
     */
    public static function unavailable_reason(string $what): string
    {
        $version = self::elementor_version();

        if (self::is_switched_off()) {
            return sprintf(
                '%s need Elementor\'s atomic elements, which are turned off on this site (Elementor %s keeps them off on sites first installed before 4.0). %s',
                $what,
                $version,
                self::HOW_TO_ENABLE
            );
        }

        return sprintf(
            '%s need Elementor 4.0+ with atomic elements on; this site runs %s. %s',
            $what,
            '' !== $version ? 'Elementor ' . $version : 'no Elementor',
            '' !== $version ? self::HOW_TO_UPGRADE : self::HOW_TO_INSTALL
        );
    }

    /** The installed Elementor version, or '' when Elementor is not loaded. */
    private static function elementor_version(): string
    {
        $version = defined('ELEMENTOR_VERSION') ? constant('ELEMENTOR_VERSION') : '';

        return is_string($version) ? $version : '';
    }
}
