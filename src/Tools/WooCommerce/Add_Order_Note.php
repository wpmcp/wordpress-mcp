<?php

namespace WPMCP\Tools\WooCommerce;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Add a note to a WooCommerce order.
 *
 * Additive only: a note is appended, never overwriting or removing existing
 * data, so there is nothing to roll back and this does not go through
 * Safe_Mutation (mirroring how additive tools like sideload-image and
 * install-plugin are exempt). A customer note (customer_note:true) shows on
 * the customer's order page; it is emailed to them only with notify:true
 * (wpmcp-pro#353, Wc_Mail_Hold). The default is a private/internal note.
 */
class Add_Order_Note
{
    public function handle(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('An order id is required.');
        }

        // The follow-up send of a customer note that was stored, not emailed.
        if (isset($args['resend_note'])) {
            return Held_Customer_Email::resend_note($id, is_numeric($args['resend_note']) ? (int) $args['resend_note'] : 0);
        }

        $note = trim((string) ($args['note'] ?? ''));
        if ('' === $note) {
            throw new \InvalidArgumentException('Note text is required.');
        }

        $order = wc_get_order($id);
        // A refund id resolves to a WC_Order_Refund, which is not an order (#942).
        if (! $order instanceof \WC_Order) {
            throw new \RuntimeException('Order not found.');
        }

        $is_customer_note = ! empty($args['customer_note']);
        $notify           = $is_customer_note && true === ($args['notify'] ?? false);
        // @phpstan-ignore class.notFound (WooCommerce is not in the analysis stubs.)
        $note_id          = Wc_Mail_Hold::run(static fn (): mixed => $order->add_order_note($note, $is_customer_note ? 1 : 0, false), $notify);

        return [
            'id'            => $id,
            'note_id'       => (int) $note_id,
            'customer_note' => $is_customer_note,
            'side_effects'  => [
                'customer_email' => $notify,
                'note'           => $is_customer_note ? Wc_Mail_Hold::note($notify) : 'A private note: nothing is sent.',
            ],
            'follow_up'     => $is_customer_note && ! $notify && in_array('customer_note', array_column(Wc_Mail_Hold::kept(), 'email_id'), true) ? [ Held_Customer_Email::note_follow_up($id, is_int($note_id) ? $note_id : 0) ] : [],
        ];
    }
}
