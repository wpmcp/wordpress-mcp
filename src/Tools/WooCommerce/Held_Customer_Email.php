<?php

declare(strict_types=1);

namespace WPMCP\Tools\WooCommerce;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Customer emails an order tool held back, and the explicit call that sends
 * one later (owner decision, 8 Dec 2026, wpmcp-pro#353).
 *
 * The order tools send no customer email unless the caller passes
 * notify:true. What they held is returned as follow_up entries: which
 * WooCommerce email (its id and title, recipient type only, never the
 * address), a plain question the AI asks the user, and the exact call that
 * sends it. The AI asks; it does not decide.
 *
 * The send is a mode of the existing tools, not a new ability:
 *  - update-order-status {id, send_held_email, status} sends the
 *    WooCommerce email of the order's current status through WooCommerce's
 *    own email class, with no status change. It is refused when the status
 *    is no longer that status, or the email does not belong to it;
 *  - add-order-note {id, resend_note} sends one customer note again through
 *    WooCommerce's customer note email.
 * Every send and every refusal is recorded in the governance audit log.
 * @api pro
 */
final class Held_Customer_Email
{
    /** Customer email id => the order status it belongs to. */
    private const STATUS_EMAILS = [
        'customer_processing_order' => 'processing',
        'customer_completed_order'  => 'completed',
        'customer_on_hold_order'    => 'on-hold',
        'customer_cancelled_order'  => 'cancelled',
        'customer_failed_order'     => 'failed',
        'customer_refunded_order'   => 'refunded',
    ];

    private const NOTE_EMAIL = 'customer_note';

    /**
     * follow_up entries for the status emails Wc_Mail_Hold kept for
     * $order_id. A kept email that no status call can send again (a
     * customer note, an extension's email) is listed with call null.
     *
     * @param array<int, array{email_id: string, title: string, object_id: int}> $kept
     * @return array<int, array<string, mixed>>
     * @api pro
     */
    public static function follow_ups(array $kept, int $order_id, string $status): array
    {
        $out = [];
        foreach ($kept as $email) {
            if ($email['object_id'] !== $order_id || self::NOTE_EMAIL === $email['email_id']) {
                continue;
            }
            $sendable = (self::STATUS_EMAILS[ $email['email_id'] ] ?? null) === $status;
            $out[]    = self::entry(
                $email['email_id'],
                $email['title'],
                $sendable
                    ? [ 'tool' => 'wpmcp/update-order-status', 'arguments' => [ 'id' => $order_id, 'send_held_email' => $email['email_id'], 'status' => $status ] ]
                    : null
            );
        }
        return $out;
    }

    /**
     * The follow_up entry for a customer note that was stored but not emailed.
     *
     * @return array<string, mixed>
     * @api pro
     */
    public static function note_follow_up(int $order_id, int $note_id): array
    {
        return self::entry(self::NOTE_EMAIL, 'Customer note', [ 'tool' => 'wpmcp/add-order-note', 'arguments' => [ 'id' => $order_id, 'resend_note' => $note_id ] ]);
    }

    /**
     * Send the customer email of $order_id's current status, with no status
     * change, through WooCommerce's own email class.
     *
     * @return array<string, mixed>
     * @api pro
     */
    public static function send_status_email(int $order_id, string $email_id, string $expected_status): array
    {
        // @phpstan-ignore function.notFound (WooCommerce is not in the analysis stubs.)
        $order = wc_get_order($order_id);
        // A refund id resolves to a WC_Order_Refund, which is not an order (#942).
        // @phpstan-ignore class.notFound (WooCommerce is not in the analysis stubs.)
        if (! $order instanceof \WC_Order) {
            throw new \RuntimeException('Order not found.');
        }
        // @phpstan-ignore class.notFound, cast.string (WooCommerce is not in the analysis stubs.)
        $current  = (string) $order->get_status();
        $expected = (string) preg_replace('/^wc-/', '', $expected_status);
        $belongs  = self::STATUS_EMAILS[ $email_id ] ?? null;

        $refusal = null;
        if (null === $belongs) {
            $refusal = sprintf('"%s" is not a customer order status email this tool sends.', $email_id);
        } elseif ('' === $expected) {
            $refusal = 'status is required with send_held_email: pass the one from the follow_up call.';
        } elseif ($current !== $expected) {
            $refusal = sprintf('Order %1$d is now %2$s, not %3$s, so the held email no longer matches it. Nothing was sent.', $order_id, $current, $expected);
        } elseif ($belongs !== $current) {
            $refusal = sprintf('"%1$s" is the %2$s email; order %3$d is %4$s. Nothing was sent.', $email_id, $belongs, $order_id, $current);
        }
        if (null !== $refusal) {
            Governance_Audit_Log::record_quietly('wpmcp/update-order-status', false, sprintf('send_held_email:%s:order=%d:refused', $email_id, $order_id));
            throw new \InvalidArgumentException(esc_html($refusal));
        }

        $email = self::email($email_id);
        $sent  = self::sending(static function () use ($email, $order_id, $order, $current): void {
            if ('refunded' === $current && method_exists($email, 'trigger_full')) {
                $email->trigger_full($order_id);
                return;
            }
            if (method_exists($email, 'trigger')) {
                $email->trigger($order_id, $order);
            }
        });

        return self::sent_reply('wpmcp/update-order-status', $order_id, $email_id, $sent);
    }

    /**
     * Send customer note $note_id of $order_id again through WooCommerce's
     * customer note email.
     *
     * @return array<string, mixed>
     * @api pro
     */
    public static function resend_note(int $order_id, int $note_id): array
    {
        // @phpstan-ignore function.notFound (WooCommerce is not in the analysis stubs.)
        $order = wc_get_order($order_id);
        // @phpstan-ignore class.notFound (WooCommerce is not in the analysis stubs.)
        if (! $order instanceof \WC_Order) {
            throw new \RuntimeException('Order not found.');
        }
        // @phpstan-ignore function.notFound (WooCommerce is not in the analysis stubs.)
        $note = wc_get_order_note($note_id);
        $ok   = is_object($note) && isset($note->order_id, $note->customer_note, $note->content)
            && is_numeric($note->order_id) && (int) $note->order_id === $order_id && true === (bool) $note->customer_note && is_string($note->content);
        if (! $ok) {
            Governance_Audit_Log::record_quietly('wpmcp/add-order-note', false, sprintf('resend_note:%d:order=%d:refused', $note_id, $order_id));
            throw new \InvalidArgumentException(esc_html(sprintf('Note %1$d is not a customer note on order %2$d. Nothing was sent.', $note_id, $order_id)));
        }

        $email   = self::email(self::NOTE_EMAIL);
        $content = $note->content;
        $sent    = self::sending(static function () use ($email, $order_id, $content): void {
            if (method_exists($email, 'trigger')) {
                $email->trigger([ 'order_id' => $order_id, 'customer_note' => $content ]);
            }
        });

        return self::sent_reply('wpmcp/add-order-note', $order_id, self::NOTE_EMAIL, $sent) + [ 'note_id' => $note_id ];
    }

    /**
     * @param array<string, mixed>|null $call
     * @return array<string, mixed>
     */
    private static function entry(string $email_id, string $title, ?array $call): array
    {
        return [
            'kind'      => 'held_customer_email',
            'email_id'  => $email_id,
            'title'     => $title,
            'recipient' => 'customer',
            'question'  => null === $call
                ? sprintf('Customer email not sent: the "%s" email. It can no longer be sent from here; send it from the order screen in wp-admin if the customer should get it.', $title)
                : sprintf('Customer email not sent. Send the "%s" email to the customer now?', $title),
            'call'      => $call,
        ];
    }

    /** WooCommerce's email object for $email_id. */
    private static function email(string $email_id): object
    {
        // @phpstan-ignore function.notFound (WooCommerce is not in the analysis stubs.)
        $wc     = WC();
        $mailer = is_object($wc) && method_exists($wc, 'mailer') ? $wc->mailer() : null;
        $emails = is_object($mailer) && method_exists($mailer, 'get_emails') ? $mailer->get_emails() : [];
        foreach (is_array($emails) ? $emails : [] as $email) {
            if (is_object($email) && property_exists($email, 'id') && $email_id === $email->id) {
                return $email;
            }
        }
        throw new \RuntimeException(esc_html(sprintf('WooCommerce has no "%s" email on this site.', $email_id)));
    }

    /** Run $send and report whether WooCommerce sent an email from it. */
    private static function sending(callable $send): bool
    {
        $sent    = false;
        $watcher = static function ($result) use (&$sent): void {
            $sent = $sent || true === (bool) $result;
        };
        add_action('woocommerce_email_sent', $watcher, 10, 1);
        try {
            $send();
        } finally {
            remove_action('woocommerce_email_sent', $watcher, 10);
        }
        return $sent;
    }

    /** @return array<string, mixed> */
    private static function sent_reply(string $ability, int $order_id, string $email_id, bool $sent): array
    {
        Governance_Audit_Log::record_quietly($ability, $sent, sprintf('send_held_email:%s:order=%d:%s', $email_id, $order_id, $sent ? 'sent' : 'not_sent'));

        return [
            'id'        => $order_id,
            'email_id'  => $email_id,
            'recipient' => 'customer',
            'sent'      => $sent,
            'note'      => $sent
                ? 'WooCommerce sent the email to the customer. Nothing else changed.'
                : 'WooCommerce did not send it: the email is switched off in its settings, or the order has no billing email. Nothing changed.',
        ];
    }
}
