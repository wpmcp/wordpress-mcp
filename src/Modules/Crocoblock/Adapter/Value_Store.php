<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

use WPMCP\Modules\Crocoblock\Value\Field_Spec;
use WPMCP\Modules\Crocoblock\Value\Value_Target;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The seam to where JetEngine keeps field values: post, term and user meta,
 * and options pages (one option array, or one option per field when the
 * page stores them separately). Field definitions come from JetEngine's own
 * registry of the fields it registered on this request.
 */
interface Value_Store
{
    /** Whether JetEngine is loaded. */
    public function present(): bool;

    /**
     * The target an object type and id name, with its post type or
     * taxonomy; null when there is no such object (or options page).
     */
    public function target(string $object_type, int|string $id): ?Value_Target;

    /**
     * The fields JetEngine registers for a target, by name: meta boxes and
     * the fields of JetEngine's own post types and taxonomies, every user
     * meta box for a user, the page's fields for an options page.
     *
     * @return array<string, Field_Spec>
     */
    public function fields(Value_Target $target): array;

    /** A field's stored value, unslashed (null when it has none). */
    public function read(Value_Target $target, string $key): mixed;

    /**
     * Store encoded values (null clears) through the same sanitizer
     * JetEngine's editor applies to the field type, then return what was
     * stored.
     *
     * @param array<string, array{spec: Field_Spec, value: mixed}> $values
     * @return array<string, mixed>
     */
    public function write(Value_Target $target, array $values): array;

    /** What a value becomes after JetEngine's sanitizer for the field type. */
    public function sanitize(Field_Spec $spec, mixed $value): mixed;

    /**
     * Every registered options page.
     *
     * @return list<array{slug: string, title: string, storage: string, fields: int}>
     */
    public function pages(): array;

    /** Whether the current user may save an options page (its capability, default manage_options). */
    public function can_edit_page(string $slug): bool;

    /**
     * The option names a write to these fields of an options page changes.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    public function page_option_names(string $slug, array $keys): array;

    /** Whether a post exists ('post') or is an attachment ('attachment'). */
    public function exists(int $id, string $kind): bool;

    /** An attachment's URL, or ''. */
    public function url_of(int $id): string;
}
