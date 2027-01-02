<?php

declare(strict_types=1);

namespace WPMCP\Tools\Migration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The parts of a text a visitor does not read: HTML tags and comments,
 * style and script blocks, and the tags of registered shortcodes. A word
 * replaced in there breaks a link, an image or a style.
 */
final class Markup_Ranges
{
    /** @param list<array{int, int}> $ranges start and end offset in bytes */
    private function __construct(private readonly array $ranges)
    {
    }

    public static function of(string $text): self
    {
        return new self(array_merge(self::tags($text), self::shortcodes($text)));
    }

    /**
     * Whether a literal or regex search is about markup itself: an address,
     * or a search that names a tag. Those replace everywhere in the text.
     */
    public static function is_wanted_by(string $search): bool
    {
        // (?<name> and (?<= are regex syntax, not tags.
        if (1 === preg_match('/[<>]/', (string) preg_replace('/\(\?<[=!]|\(\?P?<\w+>|\(\?>/', '', $search))) {
            return true;
        }

        return 1 === preg_match('~^\S*:\\\\?/\\\\?/\S*$|^//\S+$|^/[^\s/]+/\S*$|^(mailto|tel):\S*$~i', $search);
    }

    public function overlap(int $start, int $length): bool
    {
        foreach ($this->ranges as [$from, $to]) {
            if ($start < $to && $start + $length > $from) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{int, int}> */
    private static function tags(string $text): array
    {
        if (! str_contains($text, '<')) {
            return [];
        }
        $out    = [];
        $at     = 0;
        $inside = '';
        foreach (wp_html_split($text) as $piece) {
            $end = $at + strlen($piece);
            $tag = 1 === preg_match('~^<(/?[a-z!][^\s>/]*)~i', $piece, $found) ? strtolower($found[1]) : '';
            if ('' !== $inside || '' !== $tag) {
                $out[] = [ $at, $end ];
            }
            if ('' === $inside && in_array($tag, [ 'style', 'script' ], true)) {
                $inside = $tag;
            } elseif ('/' . $inside === $tag) {
                $inside = '';
            }
            $at = $end;
        }

        return $out;
    }

    /** @return list<array{int, int}> */
    private static function shortcodes(string $text): array
    {
        $tags = is_array($GLOBALS['shortcode_tags'] ?? null) ? array_keys($GLOBALS['shortcode_tags']) : [];
        if ([] === $tags || ! str_contains($text, '[')) {
            return [];
        }
        $names = implode('|', array_map(static fn (int|string $tag): string => preg_quote((string) $tag, '~'), $tags));
        preg_match_all('~\[/?(?:' . $names . ')(?=[\s/\]])[^\]]*+\]~', $text, $found, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $tag): array => [ $tag[1], $tag[1] + strlen($tag[0]) ], $found[0]);
    }
}
