<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Value;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The JetEngine definitions the crocoblock pair reads and writes. Post types
 * and taxonomies are rows of JetEngine's own tables ({prefix}jet_post_types,
 * {prefix}jet_taxonomies, keyed by an integer id); meta boxes are entries of
 * the jet_engine_meta_boxes option, keyed "meta-<n>".
 */
enum Definition_Kind: string
{
    case Post_Type = 'post_type';
    case Taxonomy  = 'taxonomy';
    case Meta_Box  = 'meta_box';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $k): string => $k->value, self::cases());
    }

    /** The JetEngine table key (post_types, taxonomies), or null for an option-backed kind. */
    public function table(): ?string
    {
        return match ($this) {
            self::Post_Type => 'post_types',
            self::Taxonomy  => 'taxonomies',
            self::Meta_Box  => null,
        };
    }

    /** JetEngine's REST route stem for this kind (jet-engine/v2/<verb>-<stem>). */
    public function route(): string
    {
        return match ($this) {
            self::Post_Type => 'post-type',
            self::Taxonomy  => 'taxonomy',
            self::Meta_Box  => 'meta-box',
        };
    }

    /** The top-level groups of the edit shape JetEngine's own editor sends and reads. */
    /** @return list<string> */
    public function groups(): array
    {
        return match ($this) {
            self::Meta_Box => [ 'general_settings', 'meta_fields' ],
            default        => [ 'general_settings', 'labels', 'advanced_settings', 'meta_fields', 'admin_columns', 'admin_filters' ],
        };
    }
}
