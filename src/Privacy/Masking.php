<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.

namespace WPMCP\Privacy;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one masking rule for personal data in LIST and EXPORT reads (issues
 * #708 and #866, and the list masking audit that followed them).
 *
 * A list or export returns many people's data in one call, so it hides the
 * personal part on the server before the data reaches the model: an email
 * keeps its first character and its domain (j***@example.com), any other
 * value keeps its first character (J***). A single-item read may return the
 * full value, under the capability its pack already requires.
 *
 * Packs call value() for names, emails, phones, IPs, user agents and every
 * free-text field that can hold them, and add masked:true to the response.
 * A name inside a longer text (a log message) is masked with name_in_text().
 * @api pro
 */
final class Masking
{
    /**
     * A value with the personal part hidden. Lists and maps are masked item
     * by item (keys stay); null, booleans and empty strings stay as they are.
     *
     * @param mixed $value
     * @return mixed
     * @api pro
     */
    public static function value($value)
    {
        if (is_array($value)) {
            return array_map([ self::class, 'value' ], $value);
        }
        if (null === $value || is_bool($value) || '' === $value) {
            return $value;
        }
        $text = (string) $value;
        if (1 === preg_match('/^([^@\s])[^@\s]*@([^@\s]+)$/u', $text, $m)) {
            return $m[1] . '***@' . $m[2];
        }
        return mb_substr($text, 0, 1) . '***';
    }

    /**
     * An email address masked (j***@example.com); other text as value() does.
     *
     * @api pro
     */
    public static function email(string $email): string
    {
        return (string) self::value(trim($email));
    }

    /**
     * Masks only the named keys of a row, leaving the rest (ids, dates,
     * statuses) readable.
     *
     * @param array<string, mixed> $row
     * @param string[]             $keys
     * @return array<string, mixed>
     * @api pro
     */
    public static function keys(array $row, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $row[ $key ] = self::value($row[ $key ]);
            }
        }
        return $row;
    }

    /**
     * A text with $name masked wherever it stands as a word of its own
     * (issue #1352): "Changed the role of user admin" reads "user a***".
     *
     * The name is left alone where it is only a run of letters inside
     * something longer: next to an ASCII letter or digit, "_", "-", "/" or
     * "\", or joined to a letter or digit by a dot (wp-admin, administrator,
     * admin.php, /home/admin/, admin.example.com). A link (scheme://...) and
     * an email address are returned as they are, so a link still works and
     * an address reaches the email mask whole: the caller masks addresses
     * afterwards (Activity_Log_Pack::mask_text()). A link or an address that
     * is the name itself is masked here.
     *
     * Everything else is a boundary, text that is not ASCII included, so in
     * doubt the name is masked. Matching is by exact case and by byte: it
     * behaves the same on text that is not valid UTF-8, and if the pattern
     * engine gives up the name is replaced everywhere rather than shown.
     * @api pro
     */
    public static function name_in_text(string $text, string $name): string
    {
        if ('' === $name || '' === $text) {
            return $text;
        }
        $masked = self::value($name);
        $masked = is_string($masked) ? $masked : '***';
        // The characters that join the name to something longer.
        $join = 'A-Za-z0-9_\\\\/-';
        // An address as Activity_Log_Pack::mask_text() reads one: what is skipped here is what that masks.
        $email = '(?<![A-Za-z0-9._%+-])[A-Za-z0-9._%+-]++@[A-Za-z0-9.-]+\.[A-Za-z]{2,}';
        $link  = '(?<![A-Za-z0-9+.-])[A-Za-z][A-Za-z0-9+.-]*+://[A-Za-z0-9._\~:/?#\[\]@!$&()*+,;=%-]++';
        $own   = '(?<![' . $join . '])(?<![A-Za-z0-9]\.)' . preg_quote($name, '~') . '(?![' . $join . '])(?!\.[A-Za-z0-9])';
        // A link or an address (group 1) is tried first, so it is consumed whole and kept.
        $out = preg_replace_callback(
            '~(' . $link . '|' . $email . ')|' . $own . '~',
            static fn (array $match): string => in_array($match[1] ?? '', [ '', $name ], true) ? $masked : $match[0],
            $text
        );
        // No result means the pattern engine gave up: mask every occurrence rather than show the name.
        return is_string($out) ? $out : str_replace($name, $masked, $text);
    }
}
