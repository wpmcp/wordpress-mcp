<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The seam to JetSmartFilters: its filters are posts of the
 * jet-smart-filters type with their settings in post meta, read and
 * written through JetSmartFilters' own filter service (the one its REST
 * endpoint and admin app use), so a filter saved here is saved exactly as
 * its editor saves it.
 */
interface Filter_Store
{
    public const POST_TYPE = 'jet-smart-filters';

    /** The meta key a filter made by a create carries its undo token under (wpmcp-pro#377). */
    public const CREATE_TOKEN_META = '_wpmcp_create_token';

    /** Whether JetSmartFilters is loaded. */
    public function present(): bool;

    /**
     * Filters, newest first.
     *
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function list(int $offset, int $limit, string $type = ''): array;

    /**
     * One filter as JetSmartFilters' service returns it (ID, title, date and
     * every registered setting), or null when there is no such filter.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array;

    /**
     * The filters a create saved under this undo token (any status).
     *
     * @return list<int>
     */
    public function created_with(string $token): array;

    /** The post status of a filter, or '' when there is none. */
    public function status(int $id): string;

    /**
     * The setting definitions the filter editor offers, by meta key:
     * type, title, option keys for a fixed choice, and the conditions under
     * which the editor shows it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function settings(): array;

    /** @return array<string, string> filter type id => label */
    public function types(): array;

    /** @return array<string, string> data source id => label */
    public function sources(): array;

    /**
     * Save changes (title and setting keys) through the filter service.
     *
     * @param array<string, mixed> $changes
     */
    public function update(int $id, array $changes): bool;

    /** Move a published filter to the trash, as JetSmartFilters' filter list does. */
    public function trash(int $id): bool;

    /**
     * Posts, pages and templates whose content names the filter (block
     * attributes, Elementor and Bricks data), at most $limit.
     *
     * @return list<array{id: int, title: string, type: string, status: string}>
     */
    public function usage(int $id, int $limit): array;
}
