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
        "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2015}" => '-', "\u{2212}" => '-',
        "\u{2026}" => '...', "\u{00D7}" => 'x', "\u{2122}" => '(tm)',
    ];

    /**
     * Folded text with invisible characters removed and every run of
     * whitespace, no-break spaces included, as one space. Null when the text
     * is not valid UTF-8.
     */
    public static function normalise(string $text): ?string
    {
        // Soft hyphens, zero width characters and direction marks.
        $text = preg_replace('/\p{Cf}+/u', '', $text);
        if (null === $text) {
            return null;
        }
        if (class_exists(\Normalizer::class)) {
            $composed = \Normalizer::normalize($text, \Normalizer::FORM_C);
            $text     = is_string($composed) ? $composed : $text;
        }
        $text = preg_replace(
            ['/-{2,}/', '/[\s\x{0085}\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u'],
            ['-', ' '],
            strtr($text, self::FOLD)
        );
        return null === $text ? null : trim($text, ' ');
    }
}
