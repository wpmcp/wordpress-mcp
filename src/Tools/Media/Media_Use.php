<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/** One place that uses an attachment, or looks as if it does. */
final class Media_Use
{
    /**
     * @param string   $place Where, in words.
     * @param bool     $sure  False for a number or a file name that may mean something else.
     * @param int|null $post  The post the place belongs to, if any.
     */
    public function __construct(public readonly string $place, public readonly bool $sure, public readonly ?int $post = null)
    {
    }
}
