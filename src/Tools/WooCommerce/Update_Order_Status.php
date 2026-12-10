<?php

namespace WPMCP\Tools\WooCommerce;

use WPMCP\MCP\Confirmation_Required;
use WPMCP\Safety\Person_Confirmation;
use WPMCP\Safety\Safe_Mutation;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Change a WooCommerce order's status.
 *
 * Routed through Safe_Mutation with the additive object_type 'wc_order', which
 * snapshots the order's prior status before the change and restores exactly
 * that status on rollback-operation. This is honestly recoverable: the tool
 * only ever changes the status, and the snapshot restores it through the
 * WC_Order CRUD setter, which writes correctly whether the store uses HPOS or
 * the legacy CPT.
 *
 * The status is validated against the store's registered order statuses so an
 * unknown value is rejected before any snapshot or write happens.
 *
 * Side effects (wpmcp-pro#353). A status change is also an event WooCommerce
 * and its extensions act on: customer emails, stock reduced or restored, and
 * on some gateways a payment captured (processing, completed) or voided
 * (cancelled). So:
 *  - customer emails go only with notify:true (Wc_Mail_Hold); store emails
 *    to the admin still go;
 *  - a move to processing, completed, cancelled or refunded needs a
 *    person's confirmation (Person_Confirmation, wpmcp-pro#369): the client
 *    asks the user, or the user approves the request in wp-admin. confirm
 *    in the arguments is not proof, because the AI writes the arguments;
 *  - the reply's side_effects says which emails went and what an undo
 *    cannot reverse, and follow_up lists each held customer email with the
 *    question the AI asks the user and the call that sends it
 *    (send_held_email, Held_Customer_Email). The undo restores the status only, and sends no
 *    customer email itself.
 */
class Update_Order_Status
{
    /** Target statuses a payment gateway may act on (capture, void, refund). */
    public const PAYMENT_STATUSES = [ 'processing', 'completed', 'cancelled', 'refunded' ];

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('An order id is required.');
        }

        // The follow-up send of a held customer email. No status change:
        // status here is the one the order must still be in.
        if (isset($args['send_held_email'])) {
            $email_id = is_string($args['send_held_email']) ? $args['send_held_email'] : '';
            $in       = $args['status'] ?? '';
            return Held_Customer_Email::send_status_email($id, $email_id, is_string($in) ? $in : '');
        }

        $status = (string) ($args['status'] ?? '');
        if ('' === $status) {
            throw new \InvalidArgumentException('A target status is required.');
        }

        $order = wc_get_order($id);
        // A refund id resolves to a WC_Order_Refund, which is not an order (#942).
        if (! $order instanceof \WC_Order) {
            throw new \RuntimeException('Order not found.');
        }

        // wc_get_order_statuses() keys are prefixed with 'wc-'; the CRUD API
        // accepts the unprefixed slug. Accept either form from the caller and
        // reduce to the bare slug for validation and for set_status().
        $slug  = (0 === strpos($status, 'wc-')) ? substr($status, 3) : $status;
        $valid = array_map(
            static fn(string $key): string => substr($key, 3),
            array_keys(wc_get_order_statuses())
        );
        if (! in_array($slug, $valid, true)) {
            throw new \InvalidArgumentException('Unknown order status: ' . esc_html($status));
        }

        $notify  = true === ($args['notify'] ?? false);
        // @phpstan-ignore class.notFound, cast.string (WooCommerce is not in the analysis stubs.)
        $current = (string) $order->get_status();
        if (in_array($slug, self::PAYMENT_STATUSES, true) && $slug !== $current) {
            // A person confirms this, never an argument the AI writes
            // (wpmcp-pro#369): the client asks the user, or the user
            // approves the recorded request in wp-admin.
            $refusal = Person_Confirmation::check('update-order-status', $args, sprintf(
                'Moving order %1$d from %2$s to %3$s lets WooCommerce and the order\'s payment gateway act on it (capture or void a payment, change stock); an undo restores the status only.',
                absint($id),
                esc_html($current),
                esc_html($slug)
            ));
            if (null !== $refusal) {
                if (Person_Confirmation::CODE_CONFIRM === $refusal['code']) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an int and two escaped status slugs in a plugin literal.
                    throw new Confirmation_Required($refusal['message']);
                }
                return new \WP_Error($refusal['code'], $refusal['message'], $refusal['data'] + [ 'status' => 409 ]);
            }
        }

        $out = Wc_Mail_Hold::run(static fn (): array => Safe_Mutation::run(
            [
                'object_type' => 'wc_order',
                'object_id'   => $id,
                'session_id'  => (string) ($args['session_id'] ?? 'default'),
                'tool_name'   => 'update-order-status',
                'args'        => $args,
            ],
            function () use ($order, $slug): void {
                $order->set_status($slug);
                $order->save();
            }
        ), $notify);

        // @phpstan-ignore class.notFound, cast.string (WooCommerce is not in the analysis stubs.)
        $now = (string) $order->get_status();

        return [
            'id'           => $id,
            'status'       => $now,
            'operation_id' => $out['operation_id'],
            'recoverable'  => true,
            'side_effects' => [
                'customer_email' => $notify,
                'note'           => Wc_Mail_Hold::note($notify) . ' WooCommerce may also have changed stock, and a payment gateway may have acted on the new status; rollback-operation restores the status only and does not reverse those.',
            ],
            'follow_up'    => $notify ? [] : Held_Customer_Email::follow_ups(Wc_Mail_Hold::kept(), $id, $now),
        ];
    }
}
