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
 * A table Media_Uses searches: which columns can name an attachment, and
 * which rows do not count.
 */
final class Media_Place
{
    /**
     * @param string       $from    The FROM clause; the searched table is "t".
     * @param string       $key     Primary key column.
     * @param string       $ref     Column with the id to name in the answer.
     * @param list<string> $columns Columns searched.
     * @param string       $label   sprintf() text for the answer, with %d for the id.
     * @param string       $where   Rows that count; literal SQL.
     * @param string|null  $post    Column with the post the row belongs to, if any.
     * @param string|null  $name    Column with the name of the value (a meta key), if any.
     * @param list<string> $numbers Names (LIKE patterns) whose plain numbers are known to be no attachment.
     */
    public function __construct(
        public readonly string $from,
        public readonly string $key,
        public readonly string $ref,
        public readonly array $columns,
        public readonly string $label,
        public readonly string $where = '1 = 1',
        public readonly ?string $post = null,
        public readonly ?string $name = null,
        public readonly array $numbers = []
    ) {
    }
}
