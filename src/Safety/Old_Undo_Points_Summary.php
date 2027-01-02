<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional.

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/** How many undo points are old, and a fingerprint that changes when that set does. */
final class Old_Undo_Points_Summary
{
    public function __construct(
        public readonly int $points,
        public readonly int $sessions,
        public readonly string $fingerprint
    ) {
    }
}
