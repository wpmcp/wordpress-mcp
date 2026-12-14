<?php

declare(strict_types=1);

namespace WPMCP\Tools\WooCommerce;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Holds WooCommerce's customer emails while one write runs (wpmcp-pro#353).
 *
 * An order status change, a customer note or a new order makes WooCommerce
 * email the customer. The order tools send those only when the caller passes
 * notify:true; otherwise the write runs inside hold(), which uses
 * WooCommerce's own mailer hooks:
 *  - every customer email (WC_Email::is_customer_email()) answers
 *    woocommerce_email_enabled_{id} with false, so its trigger sends nothing;
 *  - a store that defers its transactional emails (WC_Emails queues them for
 *    Action Scheduler) sends them now instead, for the length of the hold, so
 *    the customer ones meet that filter rather than going out after the
 *    request, when the hold is over.
 * Store emails (new, cancelled and failed order to the admin) still go.
 * Everything is put back when the write returns or throws; holds nest.
 *
 * Undo runs inside a hold too: restoring a status fires the reverse
 * transition, and an undo must not email the customer.
 * @api pro
 */
final class Wc_Mail_Hold
{
    private const QUEUE = [ 'WC_Emails', 'queue_transactional_email' ];
    private const SEND  = [ 'WC_Emails', 'send_transactional_email' ];

    private static int $depth = 0;

    /** @var string[] Email ids whose enabled filter the hold added. */
    private static array $held = [];

    /** @var array<int, array{email_id: string, title: string, object_id: int}> Customer emails the last hold kept from going out. */
    private static array $kept = [];

    /** @var array<string, int> Action => priority of a deferral swapped for a send. */
    private static array $swapped = [];

    /**
     * Run $write with customer emails held, unless $notify.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @api pro
     */
    public static function run(callable $write, bool $notify = false)
    {
        if ($notify || ! function_exists('WC') || ! class_exists('WC_Emails')) {
            if (0 === self::$depth) {
                self::$kept = [];
            }
            return $write();
        }

        if (0 === self::$depth) {
            self::hold();
        }
        ++self::$depth;
        try {
            return $write();
        } finally {
            --self::$depth;
            if (0 === self::$depth) {
                self::release();
            }
        }
    }

    /**
     * The side_effects note a tool returns, for a write that may email the customer.
     *
     * @api pro
     */
    public static function note(bool $notify): string
    {
        return $notify
            ? 'notify:true: WooCommerce sent its usual customer emails for this change. An undo does not unsend them.'
            : 'No customer email was sent (notify defaults to false); store emails to the admin still go. Each held email is listed in follow_up: ask the user whether to send it, and make its call only if they say yes.';
    }

    /**
     * woocommerce_email_enabled_{id} while a hold is on. An email that was
     * enabled and had a recipient is recorded, so the tool can offer to send
     * it later (follow_up); the address itself is never kept. $item is the
     * email's object (the order), $email the WC_Email.
     * @api pro
     */
    public static function disabled(mixed $enabled = false, mixed $item = null, mixed $email = null): bool
    {
        if (true !== (bool) $enabled || ! is_object($email) || ! method_exists($email, 'get_recipient')) {
            return false;
        }
        $recipient = $email->get_recipient();
        if (! is_string($recipient) || '' === $recipient) {
            return false;
        }
        $id    = property_exists($email, 'id') && is_string($email->id) ? $email->id : '';
        $title = method_exists($email, 'get_title') ? $email->get_title() : $id;
        $title = is_string($title) ? $title : $id;
        $order = is_object($item) && method_exists($item, 'get_id') ? $item->get_id() : 0;
        $order = is_int($order) ? $order : 0;
        if ('' !== $id) {
            self::$kept[] = [ 'email_id' => $id, 'title' => $title, 'object_id' => $order ];
        }
        return false;
    }

    /**
     * The customer emails the last finished hold kept back, oldest first.
     *
     * @return array<int, array{email_id: string, title: string, object_id: int}>
     * @api pro
     */
    public static function kept(): array
    {
        return self::$kept;
    }

    private static function hold(): void
    {
        self::$held = [];
        self::$kept = [];
        foreach (self::emails() as $email) {
            if (! method_exists($email, 'is_customer_email') || true !== $email->is_customer_email()) {
                continue;
            }
            $id = property_exists($email, 'id') && is_string($email->id) ? $email->id : '';
            if ('' === $id) {
                continue;
            }
            add_filter('woocommerce_email_enabled_' . $id, [ self::class, 'disabled' ], PHP_INT_MAX, 3);
            self::$held[] = $id;
        }

        global $wp_filter;
        self::$swapped = [];
        foreach (array_keys((array) $wp_filter) as $action) {
            $priority = has_action((string) $action, self::QUEUE);
            if (is_int($priority)) {
                self::$swapped[ (string) $action ] = $priority;
            }
        }
        foreach (self::$swapped as $action => $priority) {
            remove_action($action, self::QUEUE, $priority);
            // @phpstan-ignore argument.type (WooCommerce is not in the analysis stubs; WC_Emails exists, run() checked.)
            add_action($action, self::SEND, $priority, 10);
        }
    }

    /**
     * WooCommerce's email objects (WC_Emails::get_emails()).
     *
     * @return object[]
     */
    private static function emails(): array
    {
        // @phpstan-ignore function.notFound (WooCommerce is not in the analysis stubs; run() checked WC() exists.)
        $wc     = WC();
        $mailer = is_object($wc) && method_exists($wc, 'mailer') ? $wc->mailer() : null;
        $emails = is_object($mailer) && method_exists($mailer, 'get_emails') ? $mailer->get_emails() : [];

        return is_array($emails) ? array_filter($emails, 'is_object') : [];
    }

    private static function release(): void
    {
        foreach (self::$held as $id) {
            remove_filter('woocommerce_email_enabled_' . $id, [ self::class, 'disabled' ], PHP_INT_MAX);
        }
        foreach (self::$swapped as $action => $priority) {
            remove_action($action, self::SEND, $priority);
            // @phpstan-ignore argument.type (WooCommerce is not in the analysis stubs; WC_Emails exists, run() checked.)
            add_action($action, self::QUEUE, $priority, 10);
        }
        self::$held    = [];
        self::$swapped = [];
    }
}
