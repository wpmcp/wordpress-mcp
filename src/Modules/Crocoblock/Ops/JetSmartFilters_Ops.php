<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Api\V1\Attribute\Operations;
use WPMCP\Api\V1\Attribute\Opt_In_Gate;
use WPMCP\Api\V1\Contract\Operation_Provider;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetSmartFilters filters on the theme pair (wpmcp-pro#329). A filter is a
 * post of the jet-smart-filters type with its settings in post meta; these
 * ops read and save it through JetSmartFilters' own filter service, the one
 * its admin app and REST endpoint use, so a filter changed here is stored
 * exactly as its editor stores it.
 *
 * Reads (free, manage_options as in JetSmartFilters' REST endpoint):
 * jetsmartfilters-list, jetsmartfilters-get (with expected_hash),
 * jetsmartfilters-list-vocab (setting definitions, filter types, data
 * sources), jetsmartfilters-find-usage (the pages, posts and templates whose
 * blocks, Elementor or Bricks data name the filter).
 *
 * Writes (pro, off until the site opts in through
 * wpmcp_enable_jetsmartfilters_write): jetsmartfilters-update checks every
 * setting against the editor's own definitions (known key, an option the
 * setting offers, a number, true or false, a list of rows), needs
 * expected_hash, and is read back afterwards; jetsmartfilters-trash previews
 * where the filter is used before confirm:true. Both snapshot the filter
 * post with its meta first and are undone by rollback-operation (a trashed
 * filter is restored from the trash). Creating filters waits on module
 * snapshot types being wired into undo (wpmcp-pro#377).
 */
#[Operations(
    dispatcher: 'theme',
    host: 'JetSmartFilters',
    summary: 'JetSmartFilters filters',
)]
#[Opt_In_Gate(filter: self::ENABLE_FILTER, destructive: true, labels: 'opt_in_labels')]
final class JetSmartFilters_Ops implements Operation_Provider
{
    public const ENABLE_FILTER = 'wpmcp_enable_jetsmartfilters_write';

    public function __construct(private readonly Filter_Service $filters)
    {
    }

    /** @return array<string, array<string, mixed>> op name => definition. */
    public static function operations(): array
    {
        $id      = [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The filter id from jetsmartfilters-list' ];
        $hash    = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'expected_hash from jetsmartfilters-get; a stale one is refused as conflict' ];
        $objects = [ 'filter_id' => 'post' ];
        $gate    = self::ENABLE_FILTER;
        $read    = [ 'mode' => 'read', 'capability' => 'manage_options', 'requires' => 'requires' ];
        $write   = [
            'tier'               => 'pro',
            'capability'         => 'manage_options',
            'objects'            => $objects,
            'enabled_by_default' => (bool) apply_filters('wpmcp_enable_jetsmartfilters_write', false),
            'opt_in_filter'      => self::ENABLE_FILTER,
            'requires'           => 'requires',
            'snapshot'           => 'target',
        ];

        return [
            'jetsmartfilters-list' => $read + [
                'description'  => 'List JetSmartFilters filters, newest first: id, title, status, filter type, data source and query variable; optional type (checkboxes, select, range...); paged (limit up to 100)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'type'   => [ 'type' => 'string', 'maxLength' => 64 ],
                        'offset' => [ 'type' => 'integer', 'minimum' => 0 ],
                        'limit'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => Filter_Service::MAX_LIMIT ],
                    ],
                ],
                'handler'      => 'list',
            ],
            'jetsmartfilters-get' => $read + [
                'objects'      => $objects,
                'description'  => 'Read one JetSmartFilters filter with every setting its editor saves (_filter_type, _data_source, _source_taxonomy, _query_var, options and labels), with expected_hash for an update or trash',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'filter_id' => $id ], 'required' => [ 'filter_id' ] ],
                'validate'     => 'get_refusal',
                'handler'      => 'get',
            ],
            'jetsmartfilters-list-vocab' => $read + [
                'description'  => 'JetSmartFilters vocabularies: settings (each filter setting key with its type, allowed options and when the editor shows it), types (filter types) or sources (data sources)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'vocab' => [ 'type' => 'string', 'enum' => [ 'settings', 'types', 'sources' ] ] ],
                    'required'   => [ 'vocab' ],
                ],
                'handler'      => 'vocab',
            ],
            'jetsmartfilters-find-usage' => $read + [
                'objects'      => $objects,
                'description'  => 'Find the pages, posts and templates that show a JetSmartFilters filter (blocks, Elementor and Bricks data), up to 50',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'filter_id' => $id ], 'required' => [ 'filter_id' ] ],
                'validate'     => 'get_refusal',
                'handler'      => 'usage',
            ],
            'jetsmartfilters-update' => $write + [
                'mode'         => 'write',
                'description'  => 'Change a JetSmartFilters filter through its own filter service. changes: title and/or setting keys from jetsmartfilters-list-vocab {vocab: settings}, each checked against its definition (an option it offers, a number, true or false, a list of rows). Needs expected_hash from jetsmartfilters-get (stale: conflict). Snapshotted; undo: rollback-operation. Disabled by default (' . $gate . ' filter)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'filter_id' => $id, 'expected_hash' => $hash, 'changes' => [ 'type' => 'object', 'minProperties' => 1, 'maxProperties' => 50 ] ],
                    'required'   => [ 'filter_id', 'expected_hash', 'changes' ],
                ],
                'validate'     => 'update_refusal',
                'handler'      => 'update',
                'verify'       => 'update_holds',
            ],
            'jetsmartfilters-trash' => $write + [
                'mode'            => 'destructive',
                'description'     => 'Move a JetSmartFilters filter to the trash. Needs expected_hash and confirm:true (an unconfirmed call lists the pages and templates that show it). Snapshotted; undo: rollback-operation restores it. Disabled by default (' . $gate . ' filter)',
                'input_schema'    => [
                    'type'       => 'object',
                    'properties' => [ 'filter_id' => $id, 'expected_hash' => $hash ],
                    'required'   => [ 'filter_id', 'expected_hash' ],
                ],
                'validate'        => 'trash_refusal',
                'confirm_preview' => 'trash_preview',
                'handler'         => 'trash',
                'verify'          => 'is_trashed',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function opt_in_labels(): array
    {
        return [ self::ENABLE_FILTER => __('JetSmartFilters: change and trash filters', 'wpmcp') ];
    }

    /** @return true|array{code: string, message: string, data: array<string, mixed>} */
    public function requires(): bool|array
    {
        return $this->filters->present() ? true : [
            'code'    => 'jetsmartfilters_inactive',
            'message' => 'JetSmartFilters is not active on this site.',
            'data'    => [ 'plugin' => 'jet-smart-filters/jet-smart-filters.php' ],
        ];
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function list(array $args): array
    {
        return $this->filters->list(self::int($args['offset'] ?? 0), self::int($args['limit'] ?? 20), is_string($args['type'] ?? null) ? $args['type'] : '');
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function get_refusal(array $args): ?array
    {
        return $this->filters->not_found(self::id($args));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function get(array $args): array
    {
        return (array) $this->filters->get(self::id($args));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function vocab(array $args): array
    {
        return $this->filters->vocab(is_string($args['vocab'] ?? null) ? $args['vocab'] : 'settings');
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function usage(array $args): array
    {
        return $this->filters->usage(self::id($args));
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function update_refusal(array $args): ?array
    {
        return $this->filters->update_refusal(self::id($args), self::hash($args), self::changes($args));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function update(array $args): array
    {
        return $this->filters->update(self::id($args), self::changes($args));
    }

    /** @param array<mixed> $args */
    public function update_holds(array $args): bool
    {
        return $this->filters->holds(self::id($args), self::changes($args));
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function trash_refusal(array $args): ?array
    {
        return $this->filters->trash_refusal(self::id($args), self::hash($args));
    }

    /**
     * @param array<mixed> $args
     * @return array{message: string, data: array<string, mixed>}
     */
    public function trash_preview(array $args): array
    {
        return $this->filters->trash_preview(self::id($args));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function trash(array $args): array
    {
        return $this->filters->trash(self::id($args));
    }

    /** @param array<mixed> $args */
    public function is_trashed(array $args): bool
    {
        return $this->filters->is_trashed(self::id($args));
    }

    /**
     * The undo point of an update or trash: the filter post with its meta.
     *
     * @param array<mixed> $args
     * @return array{object_type: string, object_id: int}
     */
    public function target(array $args): array
    {
        return [ 'object_type' => 'post', 'object_id' => self::id($args) ];
    }

    /** @param array<mixed> $args */
    private static function id(array $args): int
    {
        return self::int($args['filter_id'] ?? 0);
    }

    /** @param array<mixed> $args */
    private static function hash(array $args): string
    {
        return is_string($args['expected_hash'] ?? null) ? $args['expected_hash'] : '';
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    private static function changes(array $args): array
    {
        $out = [];
        foreach (is_array($args['changes'] ?? null) ? $args['changes'] : [] as $key => $value) {
            $out[ (string) $key ] = $value;
        }
        return $out;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
