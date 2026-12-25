<?php

declare(strict_types=1);

namespace WPMCP\Admin\Connection;

use WPMCP\Admin\Connection_Page;
use WPMCP\Admin\Opt_In_Settings_Page;
use WPMCP\Governance\Opt_In_Settings;
use WPMCP\MCP\Registrar;
use WPMCP\Tools\Content\Stage_First;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The onboarding step for stage-first editing (wpmcp-pro#238, #1091): once
 * "Check connection" passes, the result recommends the Stage-first editing
 * switch and links to it on the opt-in screen.
 *
 *  - only for users who can manage options, the same capability the switch
 *    takes, so it is shown only to users who can act on it;
 *  - only while the switch is off (the opt-in screen or the filter in code)
 *    and only when this build ships the switch;
 *  - only where Elementor is active: only the Elementor write tools read the
 *    switch, so elsewhere it does nothing (wpmcp-pro#1093). Asked the way
 *    those tools are gated (Registrar::requires_loaded on their requires);
 *  - one dismissal hides it for good, per user (nonce and capability
 *    checked, as Star_Prompt does).
 */
final class Stage_First_Step
{
    /** User meta: the time the user dismissed the step. Its presence hides it. */
    public const META_KEY = 'wpmcp_stage_first_step_dismissed';

    /** Registered by name in Connection_Page::register_handlers(), which loads no class. */
    public const DISMISS_ACTION = 'wpmcp_dismiss_stage_first_step';
    public const NONCE_ACTION   = 'wpmcp_dismiss_stage_first_step';

    /** The Elementor runtime the guarded write tools require (Pro Plugin_Slots::ELEMENTOR_RUNTIME). */
    private const ELEMENTOR_RUNTIME = [ 'plugin' => [ 'elementor' => 'Elementor' ], 'class' => 'Elementor\\Plugin' ];

    public function should_show(int $user_id): bool
    {
        if ($user_id <= 0 || ! user_can($user_id, 'manage_options')) {
            return false;
        }
        if ('' !== get_user_meta($user_id, self::META_KEY, true)) {
            return false;
        }

        return isset(Opt_In_Settings::groups()[ Stage_First::FILTER ])
            && ! Stage_First::is_on()
            && Registrar::requires_loaded(self::ELEMENTOR_RUNTIME, 'elementor');
    }

    /** Draws the step for the current user, or nothing. */
    public function render(): void
    {
        if (! $this->should_show(get_current_user_id())) {
            return;
        }

        $switch_url  = admin_url('admin.php?page=' . Opt_In_Settings_Page::SLUG . '#' . Opt_In_Settings_Page::row_id(Stage_First::FILTER));
        $dismiss_url = wp_nonce_url(add_query_arg('action', self::DISMISS_ACTION, admin_url('admin-post.php')), self::NONCE_ACTION);
        ?>
        <p class="wpmcp-subhead"><?php echo esc_html__('Recommended next step', 'wpmcp'); ?></p>
        <ul class="wpmcp-next wpmcp-stage-first-step">
            <li><span class="dashicons dashicons-welcome-view-site" aria-hidden="true"></span><span>
                <?php
                echo wp_kses(sprintf(
                    /* translators: %s: link to the Stage-first editing switch */
                    __('Turn on %s so Elementor edits to a published page go to a copy first. The AI can publish the copy itself, so ask it to wait if you want to look first.', 'wpmcp'),
                    '<a href="' . esc_url($switch_url) . '">' . esc_html__('Stage-first editing', 'wpmcp') . '</a>'
                ), [ 'a' => [ 'href' => true ] ]);
                ?>
                <a href="<?php echo esc_url($dismiss_url); ?>"><?php echo esc_html__('Dismiss', 'wpmcp'); ?></a>
            </span></li>
        </ul>
        <?php
    }

    /**
     * admin_post handler for the dismissal: manage_options + nonce, then
     * back to the Connection screen.
     *
     * @param callable|null $redirector Test seam: receives the redirect URL
     *                                  instead of wp_safe_redirect + exit.
     * @return \WP_Error|null WP_Error on refusal when a $redirector is
     *                        injected; otherwise redirects and exits.
     */
    public function handle_dismiss(?callable $redirector = null): ?\WP_Error
    {
        $nonce      = is_string($_GET['_wpnonce'] ?? null) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        $authorized = current_user_can('manage_options')
            && '' !== $nonce
            && false !== wp_verify_nonce($nonce, self::NONCE_ACTION);

        if (! $authorized) {
            if (null !== $redirector) {
                return new \WP_Error('wpmcp_forbidden', __('You are not allowed to dismiss this step.', 'wpmcp'));
            }
            wp_die(esc_html__('You are not allowed to dismiss this step.', 'wpmcp'), 403);
        }

        update_user_meta(get_current_user_id(), self::META_KEY, (string) time());

        $target = admin_url('admin.php?page=' . Connection_Page::SLUG);
        if (null !== $redirector) {
            $redirector($target);
            return null;
        }

        wp_safe_redirect($target, 302, 'wpmcp');
        exit;
    }
}
