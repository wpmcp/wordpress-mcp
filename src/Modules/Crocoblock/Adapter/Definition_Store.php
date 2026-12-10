<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

use WPMCP\Modules\Crocoblock\Value\Definition_Kind;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The seam to JetEngine: stored definitions read fresh (never JetEngine's
 * in-request caches), and writes through JetEngine's own REST endpoints run
 * in-process as the calling user, so a definition saved here is saved
 * exactly as JetEngine's own editor saves it.
 */
interface Definition_Store
{
    /** Whether JetEngine is loaded. */
    public function present(): bool;

    public function available(Definition_Kind $kind): bool;

    /**
     * Every stored definition of a kind, raw (as stored), keyed by id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function raw_all(Definition_Kind $kind): array;

    /**
     * One definition in JetEngine's edit shape (general_settings, labels, ...), or null.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public function edit_shape(Definition_Kind $kind, array $raw): array;

    /**
     * Run JetEngine's add, edit or delete endpoint. Returns the response
     * data (success, item_id, notices).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function call(string $verb, Definition_Kind $kind, string $id, array $params): array;

    /** The id the next created definition of a table-backed kind will get. */
    public function next_id(Definition_Kind $kind): int;

    /** How many posts (post_type) or terms (taxonomy) a registered type holds now. */
    public function object_count(Definition_Kind $kind, string $slug): int;

    /**
     * JetEngine facts: version, active modules, which components are on,
     * whether its own Features API is on.
     *
     * @return array<string, mixed>
     */
    public function config(): array;

    /** @return list<string> the meta field types JetEngine offers. */
    public function field_types(): array;
}
