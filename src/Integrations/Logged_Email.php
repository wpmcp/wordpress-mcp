<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One logged email, rebuilt from its log row into what may be sent again
 * (issue #1484). Nothing stored is passed to wp_mail() as it is:
 *
 *  - recipients are the logged To addresses, each a valid address, without
 *    display names. One unreadable entry, or a stored value as long as its
 *    column (so perhaps cut, which could leave another person's address),
 *    makes the whole email unsendable;
 *  - Cc and Bcc are counted and left out;
 *  - of the headers only From, Reply-To and the text type survive, each
 *    parsed and built anew on one line, so a stored line break or an extra
 *    header line cannot add a recipient;
 *  - attachments are never read: the log holds only a path or a name.
 *
 * Storage differs per plugin (read in WP Mail Logging 1.17.1, Check and Log
 * Email 2.0.17, Email Log 2.64): WP Mail Logging joins recipients and headers
 * with a comma, a backslash and the letter n, and writes "Content-Type:
 * text/html" itself when an email named no type; Check and Log Email stores
 * the subject escaped and the body through wp_kses_post().
 */
final class Logged_Email
{
    private const HTML_TAG = '/<(!doctype|html|body|p|br|div|span|table|a|h[1-6]|ul|ol|li|strong|em|b|i|img)\b[^>]*>/i';

    /**
     * @param list<string>          $recipients
     * @param array<string, string> $headers    From, Reply-To and Content-Type, the ones present
     */
    private function __construct(
        public readonly array $recipients,
        public readonly string $subject,
        public readonly string $body,
        public readonly array $headers,
        public readonly int $cc,
        public readonly int $bcc,
        public readonly string $problem
    ) {
    }

    /**
     * @param array<string, mixed> $row The pack's raw row: recipient, subject, body, headers.
     * @param bool $may_be_cut Whether the stored recipients or body fill their column.
     * @param bool $escaped    Whether the plugin stores the text escaped (Check and Log Email).
     */
    public static function from_row(array $row, bool $may_be_cut, bool $escaped): self
    {
        $recipients = self::recipients(Typed::str($row['recipient'] ?? null));
        $subject    = Typed::str($row['subject'] ?? null);
        $body       = Typed::str($row['body'] ?? null);
        $lines      = self::header_lines(Typed::str($row['headers'] ?? null));
        $declared   = strtolower($lines['content-type'][0] ?? '');
        $encoding   = strtolower($lines['content-transfer-encoding'][0] ?? '');
        $type       = self::text_type($declared, $body);
        if ($escaped) {
            $subject = wp_specialchars_decode($subject, ENT_QUOTES);
            // Never in a body with markup: decoding it could turn quoted text into tags.
            $body    = 0 === preg_match(self::HTML_TAG, $body) ? wp_specialchars_decode($body, ENT_QUOTES) : $body;
        }

        $headers = [];
        if (null !== $type) {
            $charset                 = 1 === preg_match('/charset\s*=\s*"?([a-z0-9._\-]+)/', $declared, $found) ? $found[1] : 'utf-8';
            $headers['Content-Type'] = $type . '; charset=' . $charset;
        }
        $from = self::mailboxes($lines['from'] ?? []);
        if (1 === count($from)) {
            $headers['From'] = $from[0];
        }
        $reply_to = self::mailboxes($lines['reply-to'] ?? []);
        if ([] !== $reply_to) {
            $headers['Reply-To'] = implode(', ', $reply_to);
        }

        return new self(
            $recipients ?? [],
            self::one_line($subject),
            $body,
            $headers,
            self::address_count($lines['cc'] ?? []),
            self::address_count($lines['bcc'] ?? []),
            match (true) {
                $may_be_cut => 'cut',
                null === $recipients => 'recipients',
                '' === trim($body) => 'empty',
                str_contains($declared, 'multipart/'), ! in_array($encoding, [ '', '7bit', '8bit', 'binary' ], true) => 'encoded',
                default => '',
            }
        );
    }

    /** @return list<string> The headers as wp_mail() takes them. */
    public function header_list(): array
    {
        $out = [];
        foreach ($this->headers as $name => $value) {
            $out[] = $name . ': ' . $value;
        }
        return $out;
    }

    /** Everything the email would carry, for Email_Secret_Scan. */
    public function text(): string
    {
        return $this->subject . "\n" . implode("\n", $this->headers) . "\n" . $this->body;
    }

    /** The separators the plugins store, as real line breaks. */
    private static function lines(string $stored): string
    {
        return str_replace([ ',\n', '\r\n', '\n', "\r\n", "\r" ], "\n", $stored);
    }

    /** @return list<string>|null Null when there is none or one is not a plain address. */
    private static function recipients(string $stored): ?array
    {
        $out = [];
        foreach (self::entries(self::lines($stored)) as $entry) {
            $address = self::address($entry);
            if (null === $address) {
                return null;
            }
            $out[ strtolower($address) ] = $address;
        }
        return [] === $out ? null : array_values($out);
    }

    /** @return list<string> The entries of an address list; a comma inside quotes does not split. */
    private static function entries(string $list): array
    {
        $parts = preg_split('/[,\n](?=(?:[^"]*"[^"]*")*[^"]*$)/', $list);
        return array_values(array_filter(array_map('trim', false === $parts ? [ $list ] : $parts), static fn (string $part): bool => '' !== $part));
    }

    /** The address of "Name <a@b.c>" or "a@b.c", or null. */
    private static function address(string $entry): ?string
    {
        $address = 1 === preg_match('/^[^<>]*<([^<>]+)>$/', $entry, $found) ? trim($found[1]) : $entry;
        return 1 === preg_match('/[\x00-\x20\x7f,;<>"]/', $address) || false === is_email($address) ? null : $address;
    }

    /**
     * Header lines by lower-case name. A folded line (starting with a space)
     * is dropped with its value, never joined.
     *
     * @return array<string, list<string>>
     */
    private static function header_lines(string $stored): array
    {
        $out = [];
        foreach (explode("\n", self::lines($stored)) as $line) {
            if (1 === preg_match('/^([A-Za-z0-9\-]+)\s*:\s*(.*)$/', rtrim($line, ", \t"), $found)) {
                $out[ strtolower($found[1]) ][] = trim($found[2]);
            }
        }
        return $out;
    }

    /**
     * The valid mailboxes of a From or Reply-To, rebuilt.
     *
     * @param list<string> $values
     * @return list<string>
     */
    private static function mailboxes(array $values): array
    {
        $out = [];
        foreach (self::entries(implode("\n", $values)) as $entry) {
            $address = self::address($entry);
            if (null === $address) {
                continue;
            }
            $at    = strpos($entry, '<');
            $name  = false === $at ? '' : trim(str_replace([ '"', ',', ';', ':', '<', '>', '\\' ], ' ', self::one_line(substr($entry, 0, $at))));
            $out[] = '' === $name ? $address : $name . ' <' . $address . '>';
        }
        return $out;
    }

    /** @param list<string> $values */
    private static function address_count(array $values): int
    {
        return count(self::entries(implode("\n", $values)));
    }

    /**
     * text/plain or text/html, or null to leave it to the site's own default.
     * An HTML type on a body without one tag is WP Mail Logging's own
     * default, not the email's: such a body is plain text.
     */
    private static function text_type(string $declared, string $body): ?string
    {
        if (str_starts_with($declared, 'text/html')) {
            return 1 === preg_match(self::HTML_TAG, $body) ? 'text/html' : 'text/plain';
        }
        if (str_starts_with($declared, 'text/plain')) {
            return 'text/plain';
        }
        return 1 === preg_match('/^\s*<(!doctype html|html)\b/i', $body) ? 'text/html' : null;
    }

    private static function one_line(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
    }
}
