<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Api\V1\Attribute\Operations;
use WPMCP\Api\V1\Attribute\Opt_In_Gate;
use WPMCP\Api\V1\Contract\Operation_Provider;
use WPMCP\Api\V1\Value\Tier;
use WPMCP\Integrations\Support\Handler_Refusal;
use WPMCP\Modules\Crocoblock\Value\Definition_Kind;
use WPMCP\Safety\Plugin_Table_Rows_Snapshot;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetEngine definitions on the theme pair (wpmcp-pro#329), the first
 * Crocoblock ops: post types, taxonomies and meta boxes through a `kind`
 * enum instead of an op per definition type. No new top-level tool (the
 * CMB2 and ACF Extended precedent for field-definition plugins), so the
 * tools list does not grow with the number of Jet plugins covered.
 *
 * Reads (free): jetengine-get-config, jetengine-list, jetengine-get,
 * jetengine-list-vocab. Writes (pro, manage_options as in JetEngine's own
 * editor, off until the site opts in through
 * wpmcp_enable_jetengine_definitions_write): jetengine-create,
 * jetengine-update, jetengine-delete. Every write is snapshotted first (a
 * post type or taxonomy as its jet_engine table row, a meta box as the
 * jet_engine_meta_boxes option), read back afterwards and rolled back when
 * JetEngine did not keep it (verify), and undone by rollback-operation
 * with the conflict check. Update and delete take expected_hash.
 *
 * JetEngine 3.9 also ships its own create-only MCP tools; these ops add the
 * reads, safe edits and deletes, and the undo. The contributor declares no
 * Requires, so the ops stay listed while JetEngine is missing and answer
 * jetengine_inactive.
 */
#[Operations(
    dispatcher: 'theme',
    host: 'JetEngine',
    summary: 'JetEngine post types, taxonomies and meta boxes',
    not_objects: [
        'jetengine-get:id'    => 'a JetEngine definition id (its own table row or meta box key), not a WordPress object',
        'jetengine-update:id' => 'a JetEngine definition id (its own table row or meta box key), not a WordPress object',
        'jetengine-delete:id' => 'a JetEngine definition id (its own table row or meta box key), not a WordPress object',
    ],
)]
#[Opt_In_Gate(filter: self::ENABLE_FILTER, destructive: true, labels: 'opt_in_labels')]
final class JetEngine_Ops implements Operation_Provider
{
    public const ENABLE_FILTER = 'wpmcp_enable_jetengine_definitions_write';

    private const META_BOX_OPTION = 'jet_engine_meta_boxes';

    public function __construct(private readonly Definition_Service $definitions)
    {
    }

    /** @return array<string, array<string, mixed>> op name => definition. */
    public static function operations(): array
    {
        $kind  = [ 'type' => 'string', 'enum' => Definition_Kind::values() ];
        $id    = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'The definition id from jetengine-list (a number for a post type or taxonomy, meta-<n> for a meta box)' ];
        $hash  = [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'expected_hash from jetengine-get; a stale one is refused as conflict' ];
        $shape = 'the shape jetengine-get returns: general_settings (name, slug; object_type for a taxonomy; object_type and allowed_post_type for a meta box), labels, advanced_settings, meta_fields (each {title, name, type, options...}), admin_columns, admin_filters';
        $gate  = self::ENABLE_FILTER;
        $write = [
            'tier'               => Tier::Pro->value,
            'capability'         => 'manage_options',
            'enabled_by_default' => (bool) apply_filters('wpmcp_enable_jetengine_definitions_write', false),
            'opt_in_filter'      => self::ENABLE_FILTER,
            'requires'           => 'requires',
        ];
        $read  = [ 'mode' => 'read', 'capability' => 'manage_options', 'requires' => 'requires' ];

        return [
            'jetengine-get-config' => $read + [
                'description'  => 'JetEngine on this site: version, which of post types, taxonomies and meta boxes are on, their counts, active modules, and whether its own built-in AI tools are on',
                'input_schema' => [ 'type' => 'object', 'properties' => [] ],
                'handler'      => 'config',
            ],
            'jetengine-list' => $read + [
                'description'  => 'List JetEngine definitions of one kind (post_type, taxonomy, meta_box): id, slug, name and field count; paged (limit up to 100)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'kind'   => $kind,
                        'offset' => [ 'type' => 'integer', 'minimum' => 0 ],
                        'limit'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => Definition_Service::MAX_LIMIT ],
                    ],
                    'required'   => [ 'kind' ],
                ],
                'handler'      => 'list',
            ],
            'jetengine-get' => $read + [
                'description'  => 'Read one JetEngine definition in the shape its editor uses (general settings, labels, advanced settings, meta fields with their options, admin columns and filters), with expected_hash for an update or delete',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'kind' => $kind, 'id' => $id ],
                    'required'   => [ 'kind', 'id' ],
                ],
                'validate'     => 'get_refusal',
                'handler'      => 'get',
            ],
            'jetengine-list-vocab' => $read + [
                'description'  => 'JetEngine vocabularies: field_types (the meta field types a definition may use) or modules (the active JetEngine modules)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'vocab' => [ 'type' => 'string', 'enum' => [ 'field_types', 'modules' ] ] ],
                    'required'   => [ 'vocab' ],
                ],
                'handler'      => 'vocab',
            ],
            'jetengine-create' => $write + [
                'mode'         => 'write',
                'description'  => 'Create a JetEngine post type, taxonomy or meta box through JetEngine\'s own save, as its editor does. definition: ' . $shape . '. Slugs must be new; custom_storage is refused. Snapshotted; undo: rollback-operation. Disabled by default (' . $gate . ' filter)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'kind' => $kind, 'definition' => [ 'type' => 'object', 'minProperties' => 1 ] ],
                    'required'   => [ 'kind', 'definition' ],
                ],
                'validate'     => 'create_refusal',
                'snapshot'     => 'create_target',
                'handler'      => 'create',
                'verify'       => 'create_holds',
            ],
            'jetengine-update' => $write + [
                'mode'         => 'write',
                'description'  => 'Change a JetEngine definition through JetEngine\'s own save. changes: keys to merge into general_settings, labels or advanced_settings, or a whole meta_fields, admin_columns or admin_filters list to replace (send every field you keep). Needs expected_hash from jetengine-get (stale: conflict). Slug renames, custom_storage and removing fields while delete_metadata is on are refused. Snapshotted; undo: rollback-operation. Disabled by default (' . $gate . ' filter)',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [ 'kind' => $kind, 'id' => $id, 'expected_hash' => $hash, 'changes' => [ 'type' => 'object', 'minProperties' => 1 ] ],
                    'required'   => [ 'kind', 'id', 'expected_hash', 'changes' ],
                ],
                'validate'     => 'update_refusal',
                'snapshot'     => 'target',
                'handler'      => 'update',
                'verify'       => 'update_holds',
            ],
            'jetengine-delete' => $write + [
                'mode'            => 'destructive',
                'description'     => 'Delete a JetEngine definition only: posts, terms and stored values stay in the database. Needs expected_hash and confirm:true (an unconfirmed call previews what stays). Refused while delete_metadata is on, and for custom_storage post types. Snapshotted; undo: rollback-operation. Disabled by default (' . $gate . ' filter)',
                'input_schema'    => [
                    'type'       => 'object',
                    'properties' => [ 'kind' => $kind, 'id' => $id, 'expected_hash' => $hash ],
                    'required'   => [ 'kind', 'id', 'expected_hash' ],
                ],
                'validate'        => 'delete_refusal',
                'confirm_preview' => 'delete_preview',
                'snapshot'        => 'target',
                'handler'         => 'delete',
                'verify'          => 'is_gone',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function opt_in_labels(): array
    {
        return [ self::ENABLE_FILTER => __('JetEngine: create, change and delete post types, taxonomies and meta boxes', 'wpmcp') ];
    }

    /** @return true|array{code: string, message: string, data: array<string, mixed>} */
    public function requires(): bool|array
    {
        return $this->definitions->present() ? true : [
            'code'    => 'jetengine_inactive',
            'message' => 'JetEngine is not active on this site.',
            'data'    => [ 'plugin' => 'jet-engine/jet-engine.php' ],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->definitions->config();
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function list(array $args): array
    {
        $offset = is_int($args['offset'] ?? null) ? $args['offset'] : 0;
        $limit  = is_int($args['limit'] ?? null) ? $args['limit'] : 50;
        return $this->definitions->list(self::kind($args), $offset, $limit);
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function get_refusal(array $args): ?array
    {
        return $this->definitions->not_found(self::kind($args), self::text($args['id'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function get(array $args): array
    {
        return (array) $this->definitions->get(self::kind($args), self::text($args['id'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, list<string>>
     */
    public function vocab(array $args): array
    {
        if ('field_types' === ($args['vocab'] ?? null)) {
            return [ 'field_types' => $this->definitions->field_types() ];
        }
        $modules = $this->definitions->config()['active_modules'] ?? [];
        return [ 'modules' => array_values(array_map(self::text(...), is_array($modules) ? $modules : [])) ];
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function create_refusal(array $args): ?array
    {
        return $this->definitions->create_refusal(self::kind($args), self::object($args['definition'] ?? null));
    }

    /**
     * The undo point of a create: for a post type or taxonomy the table row
     * the create will fill (the id reserved now), so the undo removes it;
     * for a meta box the option.
     *
     * @param array<mixed> $args
     * @return array{object_type: string, object_id: string}
     */
    public function create_target(array $args): array
    {
        $kind = self::kind($args);
        return null === $kind->table()
            ? $this->target($args)
            : $this->row_target($kind, (string) $this->definitions->next_id($kind));
    }

    /**
     * @param array<mixed> $args
     * @param array<mixed> $context the dispatcher's context (target, operation_id).
     * @return array<string, mixed>
     */
    public function create(array $args, array $context = []): array
    {
        $kind   = self::kind($args);
        $result = $this->definitions->create($kind, self::object($args['definition'] ?? null));
        $this->check_reserved_id($kind, self::text($result['id'] ?? null), $context);
        return $result;
    }

    /** @param array<mixed> $args */
    public function create_holds(array $args, mixed $result): bool
    {
        $id = is_array($result) ? self::text($result['id'] ?? null) : '';
        return '' !== $id && $this->definitions->holds(self::kind($args), $id, self::object($args['definition'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function update_refusal(array $args): ?array
    {
        return $this->definitions->update_refusal(self::kind($args), self::text($args['id'] ?? null), self::text($args['expected_hash'] ?? null), self::object($args['changes'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function update(array $args): array
    {
        return $this->definitions->update(self::kind($args), self::text($args['id'] ?? null), self::text($args['expected_hash'] ?? null), self::object($args['changes'] ?? null));
    }

    /** @param array<mixed> $args */
    public function update_holds(array $args): bool
    {
        return $this->definitions->holds(self::kind($args), self::text($args['id'] ?? null), self::object($args['changes'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function delete_refusal(array $args): ?array
    {
        return $this->definitions->delete_refusal(self::kind($args), self::text($args['id'] ?? null), self::text($args['expected_hash'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array{message: string, data: array<string, mixed>}
     */
    public function delete_preview(array $args): array
    {
        return $this->definitions->delete_preview(self::kind($args), self::text($args['id'] ?? null));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function delete(array $args): array
    {
        return $this->definitions->delete(self::kind($args), self::text($args['id'] ?? null), self::text($args['expected_hash'] ?? null));
    }

    /** @param array<mixed> $args */
    public function is_gone(array $args): bool
    {
        return $this->definitions->is_gone(self::kind($args), self::text($args['id'] ?? null));
    }

    /**
     * The undo point of an update or delete.
     *
     * @param array<mixed> $args
     * @return array{object_type: string, object_id: string}
     */
    public function target(array $args): array
    {
        $kind = self::kind($args);
        return null === $kind->table()
            ? [ 'object_type' => 'option', 'object_id' => self::META_BOX_OPTION ]
            : $this->row_target($kind, self::text($args['id'] ?? null));
    }

    /** @return array{object_type: string, object_id: string} */
    private function row_target(Definition_Kind $kind, string $id): array
    {
        return [ 'object_type' => Plugin_Table_Rows_Snapshot::TYPE, 'object_id' => 'jet_engine:' . (string) $kind->table() . ':' . (int) $id ];
    }

    /**
     * A create's undo point names the row id reserved before the write. If
     * JetEngine stored it under another id (a concurrent insert), the undo
     * point would miss it, so the new row is removed and the write refused.
     *
     * @param array<mixed> $context
     */
    private function check_reserved_id(Definition_Kind $kind, string $id, array $context): void
    {
        $target   = $context['target'] ?? null;
        $reserved = is_array($target) ? self::text($target['object_id'] ?? null) : '';
        if (null === $kind->table() || '' === $reserved || $this->row_target($kind, $id)['object_id'] === $reserved) {
            return;
        }
        $this->definitions->discard($kind, $id);
        throw new Handler_Refusal('concurrent_create', 'Another definition was created at the same moment, so this one was not kept. Try again.');
    }

    /** @param array<mixed> $args */
    private static function kind(array $args): Definition_Kind
    {
        return Definition_Kind::from(self::text($args['kind'] ?? null));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $out[ (string) $key ] = $item;
        }
        return $out;
    }
}
