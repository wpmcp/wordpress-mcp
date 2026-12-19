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
        if (class_exists(\Normalizer::class)) {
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
