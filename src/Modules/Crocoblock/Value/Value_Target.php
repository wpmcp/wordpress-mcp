<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Value;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What a JetEngine field value belongs to: a post, term or user (by id,
 * with its post type or taxonomy as subtype), or an options page (by slug).
 */
final class Value_Target
{
    public const TYPES = [ 'post', 'term', 'user', 'options_page' ];

    public function __construct(
        public readonly string $object_type,
        public readonly int|string $id,
        public readonly string $subtype = '',
        public readonly string $term_slug = '',
    ) {
    }

    /** @return array<string, int|string> */
    public function to_array(): array
    {
        $out = [ 'object_type' => $this->object_type, 'id' => $this->id ];
        if ('' !== $this->subtype) {
            $out[ 'post' === $this->object_type ? 'post_type' : 'taxonomy' ] = $this->subtype;
        }
        return $out;
    }
}
