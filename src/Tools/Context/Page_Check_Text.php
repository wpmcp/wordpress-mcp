<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one form page text and a check's value are compared in (issue #1886).
 *
 * WordPress prints typed quotes, dashes and dots as typographic ones
 * (wptexturize), so the text an agent wrote is not the text a visitor gets.
 * Both sides are folded the same way here. Folding only makes more texts
 * equal, so it can never make an old text look gone.
 */
final class Page_Check_Text
{
    private const FOLD = [
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201B}" => "'", "\u{2032}" => "'", "\u{2039}" => "'", "\u{203A}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"', "\u{2033}" => '"', "\u{00AB}" => '"', "\u{00BB}" => '"',
        "\u{2026}" => '...', "\u{00D7}" => 'x', "\u{2122}" => '(tm)',
    ];

    private static ?bool $intl = null;

    /** Act as a PHP with or without the intl extension; null asks PHP again. */
    public static function set_intl_for_tests(?bool $intl): void
    {
        self::$intl = $intl;
    }

    private static function has_intl(): bool
    {
        return self::$intl ?? class_exists(\Normalizer::class);
    }

    /**
     * Whether this PHP, without intl, cannot tell if $page holds $value: a
     * letter and its accent may be one character on one side and two on the
     * other, and composing them takes intl. Both texts are normalised.
     */
    public static function undecided(string $value, string $page): bool
    {
        if (self::has_intl()) {
            return false;
        }
        // The marks and Korean letter parts that composition joins to what stands before them.
        $marks = '[\x{0300}-\x{036F}\x{0653}-\x{0655}\x{1100}-\x{11FF}\x{3099}\x{309A}]';
        if (1 === preg_match("/$marks/u", $value)) {
            return true;
        }
        // Plain letters read the same in both forms, unless the last one carries a mark on the page.
        return 1 === preg_match(1 === preg_match('/[^\x00-\x7F]/', $value) ? "/$marks/u" : '/' . preg_quote($value, '/') . "$marks/u", $page);
    }

    /**
     * Folded text with invisible characters removed and every run of
     * whitespace, no-break spaces included, as one space. Null when the text
     * is not valid UTF-8.
     */
    public static function normalise(string $text): ?string
    {
        // Soft hyphens, zero width characters, joiners, direction marks and the byte order mark.
        // Only these: other format characters, such as flag tags, change what a visitor sees.
        $text = preg_replace('/[\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFB}\x{1D173}-\x{1D17A}\x{E0001}]+/u', '', $text);
        if (null === $text) {
            return null;
        }
        if (self::has_intl()) {
            $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);
            $text     = is_string($composed) ? $composed : $text;
        }
        $text = preg_replace(
            // Every kind of dash, and the minus sign; a run of them is one.
            ['/[\p{Pd}\x{2212}]+/u', '/[\s\x{0085}\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u'],
            ['-', ' '],
            strtr($text, self::FOLD)
        );
        return null === $text ? null : trim($text, ' ');
    }
}
