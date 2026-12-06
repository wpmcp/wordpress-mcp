<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Safety\Rollback_Approval;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The wp-admin side of forced-rollback approval (wpmcp-pro#225): a notice
 * listing each pending request (who asked, from which MCP client, what it
 * would undo and which objects it would overwrite) with Approve and Deny.
 *
 * Both buttons post to admin-post.php, which WordPress authenticates by the
 * login cookie only; an MCP OAuth token or an Application Password cannot
 * reach it. The handler also needs the WPMCP management capability and a
 * nonce, so approval is a person's act in a browser, never an agent's.
 */
final class Rollback_Approval_Notice
{
    public const ACTION = 'wpmcp_rollback_approval';

    /** Both callbacks self-gate on capability, so registration is safe. */
    public static function register(): void
    {
        add_action('admin_notices', [ self::class, 'render' ]);
        Management_Access::add_handler('admin_post_' . self::ACTION, [ self::class, 'handle' ]);
    }

    public static function render(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            return;
        }
        $pending = array_values(array_filter(Rollback_Approval::all(), static fn (array $r): bool => 'pending' === ($r['status'] ?? '')));
        if ([] === $pending) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('WPMCP: a forced rollback is waiting for your approval', 'wpmcp') . '</strong></p>';
        echo '<p>' . esc_html__('Approving lets the agent undo its earlier change even though the objects below changed since. Those later changes are saved first as a recovery session that can bring them back. Approve only if you expect this.', 'wpmcp') . '</p>';
        foreach ($pending as $record) {
            self::render_one($record);
        }
        echo '</div>';
    }

    /** @param array<string, mixed> $record */
    private static function render_one(array $record): void
    {
        $user    = get_userdata(is_numeric($record['user_id'] ?? null) ? (int) $record['user_id'] : 0);
        $binding = is_array($record['binding'] ?? null) ? $record['binding'] : [];
        $objects = is_array($binding['objects'] ?? null) ? array_keys($binding['objects']) : [];
        $id      = is_string($record['id'] ?? null) ? $record['id'] : '';
        printf(
            '<p>%s</p>',
            esc_html(sprintf(
                /* translators: 1: user login, 2: MCP client id, 3: operation or session, 4: its id, 5: object list. */
                __('%1$s (client %2$s) asks to force the undo of %3$s %4$s, overwriting: %5$s.', 'wpmcp'),
                $user instanceof \WP_User ? $user->user_login : '?',
                is_string($record['client_id'] ?? null) && '' !== $record['client_id'] ? $record['client_id'] : '-',
                is_string($record['action'] ?? null) ? $record['action'] : '',
                is_string($record['target'] ?? null) ? $record['target'] : '',
                implode(', ', array_map('strval', $objects))
            ))
        );
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:8px">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<input type="hidden" name="approval_id" value="' . esc_attr($id) . '">';
        wp_nonce_field(self::ACTION . ':' . $id);
        echo '<button class="button button-primary" name="decision" value="approve">' . esc_html__('Approve this forced rollback', 'wpmcp') . '</button> ';
        echo '<button class="button" name="decision" value="deny">' . esc_html__('Deny', 'wpmcp') . '</button>';
        echo '</form>';
    }

    /** admin_post callback: capability and nonce, then approve or deny. */
    public static function handle(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to approve forced rollbacks.', 'wpmcp'), '', [ 'response' => 403 ]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line once known to be a string.
        $raw_id = isset($_POST['approval_id']) ? wp_unslash($_POST['approval_id']) : '';
        $id     = is_string($raw_id) ? sanitize_text_field($raw_id) : '';
        check_admin_referer(self::ACTION . ':' . $id);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line once known to be a string.
        $raw_decision = isset($_POST['decision']) ? wp_unslash($_POST['decision']) : '';
        $decision     = is_string($raw_decision) ? sanitize_key($raw_decision) : '';

        if ('approve' === $decision) {
            $result = Rollback_Approval::approve($id, get_current_user_id());
            if ($result instanceof \WP_Error) {
                wp_die(esc_html($result->get_error_message()), '', [ 'response' => 409, 'back_link' => true ]);
            }
        } else {
            Rollback_Approval::deny($id, get_current_user_id());
        }

        $back = wp_get_referer();
        wp_safe_redirect(false !== $back ? $back : admin_url());
        exit;
    }
}
