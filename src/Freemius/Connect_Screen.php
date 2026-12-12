<?php

declare(strict_types=1);

namespace WPMCP\Freemius;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The WPMCP look for the licensing SDK's connect screen: the license key
 * screen a fresh Pro install shows at admin.php?page=wpmcp, the free
 * opt-in screen, and the "Send license key" dialog opened from either.
 *
 * Presentation only. The SDK's own markup, form fields, nonces and scripts
 * stay as they are, so activation, the free-version switch and the resend
 * dialog keep working exactly as the SDK ships them. This class adds:
 *
 * - a wrapper and a brand panel around the SDK's #fs_connect box, through
 *   the SDK's connect/before and connect/after actions;
 * - a shorter, plainer license message through connect-message_on-premium
 *   (the stock one repeats the full plugin title);
 * - one stylesheet, src/Freemius/assets/connect.css, loaded only on the
 *   activation screen and scoped to it with a body class.
 *
 * The SDK prints its own connect.css inline inside the page body, after the
 * head, so every rule here is prefixed with .wpmcp-connect or the body class
 * to win on specificity rather than on order.
 *
 * The wp.org directory build ships no SDK and strips src/Freemius, so this
 * class and its stylesheet never reach that build.
 */
final class Connect_Screen
{
    public const HANDLE     = 'wpmcp-connect-screen';
    public const BODY_CLASS = 'wpmcp-connect-screen';

    /** Wires the hooks. Called once, after the SDK instance exists. */
    public static function register(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_filter('admin_body_class', [self::class, 'body_class']);

        $fs = self::sdk();
        if (null === $fs || ! is_callable([$fs, 'add_action']) || ! is_callable([$fs, 'add_filter'])) {
            return;
        }

        $fs->add_action('connect/before', [self::class, 'open']);
        $fs->add_action('connect/after', [self::class, 'close']);
        $fs->add_filter('connect-message_on-premium', [self::class, 'premium_message'], 10, 3);
    }

    /**
     * The SDK instance, or null when licensing is not loaded. Read from the
     * global the wpmcp_fs() accessor stores it in (src/Freemius/wpmcp-fs.php),
     * which Bootstrap has filled before register() runs.
     */
    private static function sdk(): ?object
    {
        $fs = $GLOBALS['wpmcp_fs'] ?? null;

        return is_object($fs) ? $fs : null;
    }

    /** Whether the current request renders the SDK's activation screen. */
    public static function is_screen(): bool
    {
        $fs = self::sdk();

        return null !== $fs && is_callable([$fs, 'is_activation_page']) && true === (bool) $fs->is_activation_page();
    }

    /** admin_enqueue_scripts: the stylesheet, on the activation screen only. */
    public static function enqueue(): void
    {
        if (! self::is_screen()) {
            return;
        }

        wp_enqueue_style(self::HANDLE, plugins_url('assets/connect.css', __FILE__), [], self::version());
    }

    /**
     * admin_body_class: scopes the dialog rules, which the SDK appends to
     * <body> outside the connect box.
     */
    public static function body_class(mixed $classes): string
    {
        $classes = is_string($classes) ? $classes : '';

        return self::is_screen() ? $classes . ' ' . self::BODY_CLASS : $classes;
    }

    /**
     * connect/before: opens the card and prints the brand panel.
     *
     * @param mixed $state The SDK's activation state array.
     */
    public static function open(mixed $state = []): void
    {
        $state      = is_array($state) ? $state : [];
        $is_license = true === (bool) ($state['is_license_activation'] ?? false);

        echo '<div class="wpmcp-connect"><div class="wpmcp-connect__card">';
        echo '<div class="wpmcp-connect__brand">';
        echo self::arc_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a constant SVG built in this class, no input.
        echo '<div class="wpmcp-connect__brand-text">';
        echo '<p class="wpmcp-connect__product">' . esc_html($is_license ? __('WPMCP Pro', 'wpmcp') : __('WPMCP', 'wpmcp')) . '</p>';
        echo '<p class="wpmcp-connect__tagline">' . esc_html__('Your AI agents edit the site. Every change keeps a way back.', 'wpmcp') . '</p>';
        echo '</div>';
        if ($is_license) {
            echo '<p class="wpmcp-connect__hint">' . esc_html__('Your license key is in the purchase confirmation email.', 'wpmcp') . '</p>';
        }
        echo '</div>';
        echo '<div class="wpmcp-connect__form">';
    }

    /**
     * connect/after: closes what open() started.
     *
     * @param mixed $state The SDK's activation state array (unused).
     */
    public static function close(mixed $state = []): void
    {
        unset($state);
        echo '</div></div></div>';
    }

    /**
     * connect-message_on-premium: the license screen's message. The SDK
     * prints it inside a <p>, so it is inline markup only.
     *
     * @param mixed $message    The SDK's message (replaced).
     * @param mixed $first_name The user's first name (unused).
     * @param mixed $name       The plugin title (unused: it is the long one).
     */
    public static function premium_message(mixed $message = '', mixed $first_name = '', mixed $name = ''): string
    {
        unset($message, $first_name, $name);

        return '<span class="wpmcp-connect__title">' . esc_html__('Activate your license', 'wpmcp') . '</span>'
            . '<span class="wpmcp-connect__lead">' . esc_html__('Paste your license key below. Pro turns on as soon as the key is accepted.', 'wpmcp') . '</span>';
    }

    /**
     * The brand panel's undo arc: the circular arrow of the WPMCP mark,
     * drawn large. Decorative, so hidden from assistive technology.
     */
    private static function arc_svg(): string
    {
        return '<svg class="wpmcp-connect__arc" viewBox="0 0 400 400" aria-hidden="true" focusable="false">'
            . '<circle class="wpmcp-connect__arc-track" cx="200" cy="200" r="172" />'
            . '<path class="wpmcp-connect__arc-line" d="M212 372 A172 172 0 0 1 188 28" />'
            . '<path class="wpmcp-connect__arc-head" d="M186 11 L236 39 L186 68 Z" />'
            . '</svg>';
    }

    /** The cache-busting version, or false for core's default. */
    private static function version(): string|false
    {
        $version = defined('WPMCP_VERSION') ? constant('WPMCP_VERSION') : '';

        return is_string($version) && '' !== $version ? $version : false;
    }
}
