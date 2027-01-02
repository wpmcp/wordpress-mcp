<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * How one attachment is written in stored data: its id in the forms blocks,
 * shortcodes, JSON and serialized arrays use, and its address plain,
 * percent-encoded and as JSON escapes it.
 *
 * sure_*() are SQL LIKE patterns that can hardly mean anything else.
 * possible() is a regular expression for the rest: a plain number or list of
 * numbers, or the file name under another address. It has no repeated groups
 * and no word boundaries, so that MySQL 5.7, MySQL 8 and MariaDB read it the
 * same way and none of them gives up on a long value.
 */
final class Media_Patterns
{
    private readonly string $n;

    /** @param list<string> $stems Media_Uses::path_stems() of the attachment. */
    public function __construct(private readonly \wpdb $db, private readonly int $id, private readonly array $stems)
    {
        $this->n = (string) $id;
    }

    /**
     * For text with markup. An id outside these forms says nothing there.
     *
     * @return list<string>
     */
    public function sure_in_content(): array
    {
        $n = $this->n;

        return [
            ...$this->likes([ 'wp-image-' . $n . '"', 'wp-image-' . $n . ' ', 'ids="' . $n . '"', 'ids="' . $n . ',', ...$this->json_forms() ]),
            $this->like_after('ids="', ',' . $n . ','),
            $this->like_after('ids="', ',' . $n . '"'),
            ...$this->json_lists(),
            ...$this->addresses(),
        ];
    }

    /**
     * For stored settings: JSON ("id":5), serialized (s:13:"attachment_id";i:5;) and the address.
     *
     * @return list<string>
     */
    public function sure_in_data(): array
    {
        $text  = 's:' . strlen($this->n) . ':"' . $this->n . '";';
        $forms = [];
        foreach ([ 'id"', 'Id"', '"custom_logo"', '"header_video"' ] as $key) {
            array_push($forms, $key . ';i:' . $this->n . ';', $key . ';' . $text);
        }

        return [ ...$this->likes([ ...$this->json_forms(), ...$forms ]), $this->like_after('ids";a:', ';i:' . $this->n . ';'), $this->like_after('ids";a:', $text), ...$this->json_lists(), ...$this->addresses() ];
    }

    /**
     * Plain ids and lists of them, sure only under a name that says picture (see NAMES).
     *
     * @return list<string>
     */
    public function plain_ids(): array
    {
        $n = $this->db->esc_like($this->n);

        return [ $n, $n . ',%', '%,' . $n, '%,' . $n . ',%', '%, ' . $n . ',%', '%, ' . $n, '%;i:' . $n . ';%', '%"' . $n . '"%', '%[' . $n . ',%', '%[' . $n . ']%', '%,' . $n . ']%' ];
    }

    public function possible_id(): string
    {
        $n = $this->n;

        return implode('|', [
            '(^|[,"\'=]|\\[|u0022|&quot;) *' . $n . ' *([,"\'&]|\\\\|\\]|$)',
            ': *' . $n . ' *(,|\\}|\\])',
            'i:' . $n . ';',
            '(attachment_id=|attachment_|wp-att-)' . $n . '([^0-9]|$)',
        ]);
    }

    /** The file name after any address (a CDN, an image proxy, doubly escaped JSON); null without a file. */
    public function possible_name(): ?string
    {
        $names = self::names($this->stems);

        return [] === $names ? null : '(/|%2F)(' . implode('|', $names) . ')(-scaled|-rotated|-pdf|-e[0-9]+|-[0-9]+x[0-9]+)*[.]';
    }

    /**
     * One expression that every pattern above implies, for many files at once.
     *
     * @param list<int>    $ids
     * @param list<string> $stems The stems of all of them.
     */
    public static function mention(array $ids, array $stems): string
    {
        $names = self::names($stems);

        // No word boundaries around the ids: they made MariaDB some twenty
        // times slower, and the patterns tell 12 from 123 anyway.
        return implode('|', $ids) . ([] === $names ? '' : '|(/|%2F)(' . implode('|', $names) . ')[.-]');
    }

    /**
     * The file names of stems in every spelling, as regular expressions.
     *
     * @param list<string> $stems
     * @return list<string>
     */
    private static function names(array $stems): array
    {
        $names = [];
        foreach ($stems as $stem) {
            foreach (self::spellings(wp_basename($stem)) as $name) {
                $quoted = (string) preg_replace('/[^A-Za-z0-9_\x80-\xFF]/', '\\\\$0', $name);
                // JSON in JSON writes the backslash of \u00f6 twice, and so on.
                $names[] = str_replace('\\\\', '\\\\+', $quoted);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * A path as it is, percent-encoded and JSON-escaped, and each of these
     * with its accents as one sign and as two.
     *
     * @return non-empty-list<string>
     */
    private static function spellings(string $path): array
    {
        $forms = [ $path ];
        if (1 === preg_match('/[\x80-\xFF]/', $path) && class_exists(\Normalizer::class)) {
            $forms = [ $path, ...array_filter([ \Normalizer::normalize($path, \Normalizer::FORM_C), \Normalizer::normalize($path, \Normalizer::FORM_D) ], 'is_string') ];
        }
        $all = [];
        foreach ($forms as $form) {
            if ('' !== $form) {
                array_push($all, $form, str_replace('%2F', '/', rawurlencode($form)), trim((string) wp_json_encode($form, JSON_UNESCAPED_SLASHES), '"'));
            }
        }

        return [ $path, ...array_values(array_filter(array_unique($all), static fn (string $form): bool => '' !== $form && $form !== $path)) ];
    }

    /**
     * "/2024/01/photo." and "/2024/01/photo-", plain and with the escaped
     * slashes JSON builder data stores.
     *
     * @return list<string>
     */
    private function addresses(): array
    {
        $needles = [];
        foreach ($this->stems as $stem) {
            foreach (self::spellings($stem) as $form) {
                foreach ([ '.', '-' ] as $next) {
                    $plain = '/' . $form . $next;
                    array_push($needles, $plain, str_replace('/', '\\/', $plain));
                }
            }
        }

        return $this->likes($needles);
    }

    /**
     * JSON ("id":5, "mediaId":"5", "ids":[4,5]) forms of the id.
     *
     * @return list<string>
     */
    private function json_forms(): array
    {
        $n     = $this->n;
        $forms = [ 'ids":[' . $n . ',', 'ids":[' . $n . ']' ];
        foreach ([ 'id', 'Id' ] as $key) {
            array_push($forms, $key . '":' . $n . ',', $key . '":' . $n . '}', $key . '":' . $n . ']', $key . '":"' . $n . '"');
        }

        return $forms;
    }

    /** @return list<string> */
    private function json_lists(): array
    {
        return [ $this->like_after('ids":[', ',' . $this->n . ','), $this->like_after('ids":[', ',' . $this->n . ']') ];
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function likes(array $needles): array
    {
        return array_map(fn (string $needle): string => '%' . $this->db->esc_like($needle) . '%', $needles);
    }

    /** A LIKE for $tail somewhere after $head, e.g. an id inside ids="...". */
    private function like_after(string $head, string $tail): string
    {
        return '%' . $this->db->esc_like($head) . '%' . $this->db->esc_like($tail) . '%';
    }
}
