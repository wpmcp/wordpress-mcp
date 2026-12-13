<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Safety\Person_Confirmation;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The wp-admin side of person approval (wpmcp-pro#369): a notice listing
 * each pending money or closing action an AI asked for through a client
 * that cannot ask the user itself, with Approve and Deny.
 *
 * Both buttons post to admin-post.php, which WordPress authenticates by the
 * login cookie only; an MCP OAuth token or an Application Password cannot
 * reach it. The handler checks a nonce, and Person_Confirmation lets only
 * the user who asked or a WPMCP site manager decide, so approval is a
 * person's act in a browser, never the AI's.
 */
final class Person_Approval_Notice
{
    public const ACTION = 'wpmcp_person_approval';

    /** Both callbacks self-gate on the logged-in user. */
    public static function render(): void
    {
        $user    = get_current_user_id();
        $pending = $user > 0 ? Person_Confirmation::pending_for($user) : [];
        if ([] === $pending) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('WPMCP: an AI action is waiting for your approval', 'wpmcp') . '</strong></p>';
        echo '<p>' . esc_html__('The AI asked to run the action below through a client that cannot ask you directly. Nothing has run yet. Approve only if you asked for it.', 'wpmcp') . '</p>';
        foreach ($pending as $record) {
            $requester = get_userdata(is_numeric($record['user_id'] ?? null) ? (int) $record['user_id'] : 0);
            printf(
                '<p>%s</p>',
                esc_html(sprintf(
                    /* translators: 1: user login, 2: MCP client id, 3: tool, 4: what the action does. */
                    __('%1$s (client %2$s), %3$s: %4$s', 'wpmcp'),
                    $requester instanceof \WP_User ? $requester->user_login : '?',
                    is_string($record['client_id'] ?? null) && '' !== $record['client_id'] ? $record['client_id'] : '-',
                    is_string($record['gate'] ?? null) ? $record['gate'] : '',
                    is_string($record['what'] ?? null) ? $record['what'] : ''
                ))
            );
            $id = is_string($record['id'] ?? null) ? $record['id'] : '';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-bottom:8px">';
            echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
            echo '<input type="hidden" name="approval_id" value="' . esc_attr($id) . '">';
            wp_nonce_field(self::ACTION . ':' . $id);
            echo '<button class="button button-primary" name="decision" value="approve">' . esc_html__('Approve', 'wpmcp') . '</button> ';
            echo '<button class="button" name="decision" value="deny">' . esc_html__('Deny', 'wpmcp') . '</button>';
            echo '</form>';
        }
        echo '</div>';
    }

    /** admin_post callback: nonce, then approve or deny as the logged-in user. */
    public static function handle(): void
    {
        // Any account that can sign in to wp-admin may get this far; who may
        // decide (the requester or a site manager) is Person_Confirmation's
        // check on the record itself.
        $user = get_current_user_id();
        if ($user <= 0 || ! current_user_can('read')) {
            wp_die(esc_html__('You must be logged in to approve AI actions.', 'wpmcp'), '', [ 'response' => 403 ]);
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line once known to be a string.
        $raw_id = isset($_POST['approval_id']) ? wp_unslash($_POST['approval_id']) : '';
        $id     = is_string($raw_id) ? sanitize_text_field($raw_id) : '';
        check_admin_referer(self::ACTION . ':' . $id);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line once known to be a string.
        $raw_decision = isset($_POST['decision']) ? wp_unslash($_POST['decision']) : '';
        $decision     = is_string($raw_decision) ? sanitize_key($raw_decision) : '';

        if ('approve' === $decision) {
            $result = Person_Confirmation::approve($id, $user);
            if ($result instanceof \WP_Error) {
                wp_die(esc_html($result->get_error_message()), '', [ 'response' => 409, 'back_link' => true ]);
            }
        } else {
            Person_Confirmation::deny($id, $user);
        }

        $back = wp_get_referer();
        wp_safe_redirect(false !== $back ? $back : admin_url());
        exit;
    }
}
