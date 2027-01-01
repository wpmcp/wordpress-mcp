<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * emaillog-resend-email (issues #1484 to #1486): send one logged email again
 * through wp_mail(), to the addresses it was logged for and nobody else.
 *
 * Real mail that cannot be taken back, so: off until a person switches on
 * wpmcp_enable_email_resend; manage_options; confirm:true in the call's own
 * arguments, with a preview of exactly what would go out before it; at most
 * Email_Resend_Limit::per_hour() per site in any hour, previews not counted.
 * There is no recipient argument. An email that holds a password, a code or a
 * one-time link (Email_Secret_Scan) is refused without showing it, and one
 * that cannot be rebuilt faithfully (Logged_Email) is refused too. No plugin's
 * own resend code is called.
 *
 * Besides the decision the dispatcher records for every op, each send,
 * failed send and refusal lands in the governance audit log with the source
 * and the log id, never an address.
 */
final class Email_Log_Resend
{
    public const OPERATION = 'emaillog-resend-email';

    public const ENABLE_FILTER = 'wpmcp_enable_email_resend';

    private const AUDIT_NAME = 'wpmcp/plugin-data-' . self::OPERATION;

    private const PROBLEMS = [
        'cut'        => 'The log may have cut off its recipients or its text, so it cannot be sent again safely.',
        'recipients' => 'Its logged recipients cannot be read as plain email addresses, so it cannot be sent again safely.',
        'empty'      => 'The log holds no text for it, so there is nothing to send. The log plugin may be set not to store email content.',
        'encoded'    => 'It was logged in a multipart or encoded form that cannot be checked for one-time links, so it is not sent again.',
    ];

    /**
     * @param \Closure(array<string, mixed>): (Logged_Email|null) $find The logged email the args name.
     * @param \Closure(array<string, mixed>): (array{code: string, message: string, data: array<string, mixed>}|null) $missing The refusal when there is none.
     * @param \Closure(array<string, mixed>): string $source The log the args name.
     */
    public function __construct(
        private readonly \Closure $find,
        private readonly \Closure $missing,
        private readonly \Closure $source,
        private readonly Email_Resend_Limit $limit
    ) {
    }

    /**
     * @param array<string, mixed> $base   capability and requires, shared with the reads
     * @param array<string, mixed> $source the source argument's schema
     * @return array<string, array<string, mixed>>
     */
    public function definitions(array $base, array $source): array
    {
        return [
            self::OPERATION => array_merge($base, [
                'mode'               => 'destructive',
                'undoable'           => false,
                'enabled_by_default' => Typed::bool(apply_filters('wpmcp_enable_email_resend', false)),
                'opt_in_filter'      => self::ENABLE_FILTER,
                'description'        => 'Send one logged email again, only to the To addresses it was logged for. Cannot be undone. Without confirm:true it shows recipients, subject and size and sends nothing. Cc, Bcc and attachments are left out. Refused when it holds a password, code or one-time link. At most 5 an hour per site. source when several plugins are active. Disabled by default (wpmcp_enable_email_resend filter)',
                'input_schema'       => [
                    'type'       => 'object',
                    'properties' => [
                        'source' => $source,
                        'id'     => [ 'type' => 'integer', 'minimum' => 1 ],
                    ],
                    'required'   => [ 'id' ],
                ],
                'validate'           => fn (array $args): ?array => $this->refusal(Typed::map($args)),
                'confirm_preview'    => fn (array $args): array => $this->preview(Typed::map($args)),
                'handler'            => fn (array $args): array => $this->resend(Typed::map($args)),
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private function refusal(array $args): ?array
    {
        $missing = ($this->missing)($args);
        if (null !== $missing) {
            return $missing;
        }
        return $this->problem(($this->find)($args), $args);
    }

    /**
     * Why this logged email may not go out, or null.
     *
     * @param array<string, mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private function problem(?Logged_Email $email, array $args): ?array
    {
        $data = [ 'id' => Typed::int($args['id'] ?? null) ];
        if (null === $email) {
            return [ 'code' => 'email_not_found', 'message' => 'That logged email is no longer there.', 'data' => $data ];
        }
        // Before any other problem, so the answer and the audit log name the reason that matters most.
        if (Email_Secret_Scan::found($email->text())) {
            $this->audit(false, 'one-time-secret', $args);
            return [
                'code'    => 'email_holds_secret',
                'message' => 'This email looks like it holds a password, a code or a one-time link (password reset, login, activation), so WPMCP does not send it again. Nothing was sent. Have the site send a new one instead, for example with a new password reset request.',
                'data'    => $data,
            ];
        }
        if ('' !== $email->problem) {
            return [ 'code' => 'email_not_resendable', 'message' => self::PROBLEMS[ $email->problem ] . ' Nothing was sent.', 'data' => $data + [ 'reason' => $email->problem ] ];
        }
        return null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array{message: string, data: array<string, mixed>}
     */
    private function preview(array $args): array
    {
        $email = $this->email($args);
        $data  = $this->summary($args, $email) + [ 'sent' => false, 'resends_left_this_hour' => $this->limit->left() ];
        return [
            'message' => sprintf(
                'send the email "%1$s" (%2$s) again to %3$s. %4$sAttachments are not sent again. A sent email cannot be undone. Nothing has been sent yet.',
                $email->subject,
                size_format(strlen($email->body)),
                implode(', ', $email->recipients),
                0 < $email->cc + $email->bcc ? sprintf('%d Cc and %d Bcc entries are left out. ', $email->cc, $email->bcc) : ''
            ),
            'data'    => $data,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function resend(array $args): array
    {
        $email = $this->email($args);
        $wait  = $this->limit->claim();
        if (0 < $wait) {
            $this->audit(false, 'rate-limited', $args);
            throw new Operation_Refused(
                'resend_limit_reached',
                esc_html(sprintf('This site sends at most %1$d logged emails again per hour. Nothing was sent. The next one is allowed in %2$d minutes, at %3$s UTC.', Email_Resend_Limit::per_hour(), (int) ceil($wait / MINUTE_IN_SECONDS), gmdate('Y-m-d H:i:s', time() + $wait))),
                [ 'retry_after' => $wait, 'limit' => Email_Resend_Limit::per_hour() ] // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- two integers, returned as JSON data.
            );
        }

        $error = $this->send($email);
        $this->audit(null === $error, null === $error ? 'sent' : 'failed', $args);
        if (null !== $error) {
            throw new Operation_Refused('resend_failed', esc_html('The email was not accepted for sending; the attempt counts toward the hourly limit. ' . $error));
        }

        return $this->summary($args, $email) + [
            'sent'                   => true,
            'resends_left_this_hour' => $this->limit->left(),
            'note'                   => 'The site\'s mailer accepted the email; delivery is confirmed only when it arrives. It cannot be undone.',
        ];
    }

    /** Null when wp_mail() accepted it, otherwise why not, redacted as the log reads redact errors. */
    private function send(Logged_Email $email): ?string
    {
        $error    = '';
        $listener = static function (mixed $failure) use (&$error): void {
            $error = $failure instanceof \WP_Error ? $failure->get_error_message() : $error;
        };
        add_action('wp_mail_failed', $listener);
        try {
            $sent = wp_mail($email->recipients, $email->subject, $email->body, $email->header_list());
        } catch (\Throwable $e) {
            $sent  = false;
            $error = $e->getMessage();
        } finally {
            remove_action('wp_mail_failed', $listener);
        }
        if ($sent) {
            return null;
        }
        return '' === $error
            ? 'wp_mail() gave no reason: a plugin may have blocked it.'
            : mb_substr(Activity_Log_Pack::mask_text(Email_Log_Pack::redact_links($error)), 0, Email_Log_Pack::ERROR_LIST);
    }

    /**
     * The email to send, read and checked again: the row may have changed
     * since validate() ran.
     *
     * @param array<string, mixed> $args
     */
    private function email(array $args): Logged_Email
    {
        $email   = ($this->find)($args);
        $refusal = $this->problem($email, $args);
        if (null === $email || null !== $refusal) {
            throw new Operation_Refused(esc_html($refusal['code'] ?? 'email_not_found'), esc_html($refusal['message'] ?? 'That logged email is no longer there.'));
        }
        return $email;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function summary(array $args, Logged_Email $email): array
    {
        return [
            'source'               => ($this->source)($args),
            'id'                   => Typed::int($args['id'] ?? null),
            'recipients'           => $email->recipients,
            'subject'              => $email->subject,
            'size_bytes'           => strlen($email->body),
            'headers'              => $email->headers,
            'cc_left_out'          => $email->cc,
            'bcc_left_out'         => $email->bcc,
            'attachments_included' => false,
            'undoable'             => false,
        ];
    }

    /** @param array<string, mixed> $args */
    private function audit(bool $allowed, string $outcome, array $args): void
    {
        Governance_Audit_Log::record_quietly(self::AUDIT_NAME, $allowed, sprintf('email-resend:%s:%s:%d', $outcome, ($this->source)($args), Typed::int($args['id'] ?? null)));
    }
}
