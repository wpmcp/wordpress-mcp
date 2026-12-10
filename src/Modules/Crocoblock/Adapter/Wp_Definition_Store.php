<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

use WPMCP\Api\V1\Attribute\Provides;
use WPMCP\Modules\Crocoblock\Value\Definition_Kind;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Definition_Store on a live JetEngine (confirmed against JetEngine 3.9.2):
 *
 * - post types and taxonomies are rows of jet_engine()->db's tables
 *   (Jet_Engine_DB::tables(): {prefix}jet_post_types, {prefix}jet_taxonomies;
 *   status 'publish' for JetEngine's own, 'built-in' for edited core types,
 *   which are left out). They are read straight from the table, so
 *   JetEngine's per-request query_cache never hides another writer's change.
 * - meta boxes are the jet_engine_meta_boxes option, read from the options
 *   table for the same reason.
 * - the edit shape comes from each data manager's own filter_item_for_edit()
 *   or get_item_for_edit(), the shape JetEngine's editor loads.
 * - writes go through JetEngine's REST endpoints (jet-engine/v2/add-<kind>,
 *   edit-<kind>/<id>, delete-<kind>/<id>) with rest_do_request(), so they
 *   run JetEngine's permission check (manage_options), sanitizers, hooks
 *   and rewrite flush exactly as its editor does. Delete never passes an
 *   action, so posts and terms of the type are neither deleted nor moved.
 */
#[Provides(Definition_Store::class)]
final class Wp_Definition_Store implements Definition_Store
{
    /** The meta field types JetEngine 3.9.2's meta box editor offers (components/meta-boxes/pages/edit.php). */
    private const FIELD_TYPES = [
        'text', 'date', 'time', 'datetime-local', 'textarea', 'wysiwyg', 'switcher', 'checkbox', 'iconpicker',
        'media', 'gallery', 'radio', 'repeater', 'select', 'number', 'colorpicker', 'posts', 'taxonomy', 'html',
    ];

    private const META_BOX_OPTION = 'jet_engine_meta_boxes';

    public function present(): bool
    {
        return function_exists('jet_engine');
    }

    public function available(Definition_Kind $kind): bool
    {
        return null !== $this->data_manager($kind);
    }

    /** @return array<string, array<string, mixed>> */
    public function raw_all(Definition_Kind $kind): array
    {
        $table = $kind->table();
        if (null === $table) {
            $out = [];
            foreach ($this->meta_box_option() as $id => $entry) {
                if (is_array($entry)) {
                    $out[ (string) $id ] = $this->string_keys($entry);
                }
            }
            return $out;
        }

        $db   = $this->db();
        $name = $this->table_name($table);
        if (null === $db || null === $name) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a definition must be read as stored now, not from JetEngine's in-request cache.
        $rows = $db->get_results((string) $db->prepare('SELECT * FROM %i WHERE status = %s ORDER BY id ASC', $name, 'publish'), ARRAY_A);
        $out  = [];
        foreach ((array) $rows as $row) {
            if (is_scalar($row['id'] ?? null)) {
                $out[ (string) $row['id'] ] = $this->string_keys($row);
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public function edit_shape(Definition_Kind $kind, array $raw): array
    {
        $data = $this->data_manager($kind);
        if (null === $data) {
            return [];
        }
        if (Definition_Kind::Meta_Box === $kind) {
            if (method_exists($data, 'reset_raw_cache')) {
                $data->reset_raw_cache();
            }
            $id    = is_scalar($raw['id'] ?? null) ? (string) $raw['id'] : '';
            $shape = method_exists($data, 'get_item_for_edit') ? $data->get_item_for_edit($id) : [];
            return is_array($shape) ? $this->string_keys($shape) : [];
        }
        $shape = method_exists($data, 'filter_item_for_edit') ? $data->filter_item_for_edit($raw) : [];
        return is_array($shape) ? $this->string_keys($shape) : [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function call(string $verb, Definition_Kind $kind, string $id, array $params): array
    {
        $route  = '/jet-engine/v2/' . $verb . '-' . $kind->route() . ('' === $id ? '' : '/' . rawurlencode($id));
        $method = 'delete' === $verb ? 'DELETE' : 'POST';
        $req    = new \WP_REST_Request($method, $route);
        if ('' !== $id) {
            $params['id'] = $id;
        }
        foreach ($params as $key => $value) {
            $req->set_param($key, $value);
        }
        $res = rest_do_request($req);
        $this->reset_caches($kind);
        if ($res->is_error()) {
            $error   = $res->as_error();
            $message = $error instanceof \WP_Error ? $error->get_error_message() : 'request failed';
            return [ 'success' => false, 'notices' => [ [ 'message' => $message ] ], 'status' => $res->get_status() ];
        }
        $data = $res->get_data();
        return is_array($data) ? $this->string_keys($data) : [ 'success' => false ];
    }

    public function next_id(Definition_Kind $kind): int
    {
        $table = $kind->table();
        $name  = null === $table ? null : $this->table_name($table);
        $db    = $this->db();
        if (null === $name || null === $db) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reserving the id a create will get, so its undo point names that row.
        $max = $db->get_var((string) $db->prepare('SELECT MAX(id) FROM %i', $name));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
        $status = $db->get_row((string) $db->prepare('SHOW TABLE STATUS LIKE %s', $name), ARRAY_A);
        $auto   = is_array($status) && is_numeric($status['Auto_increment'] ?? null) ? (int) $status['Auto_increment'] : 0;
        return max((is_numeric($max) ? (int) $max : 0) + 1, $auto);
    }

    public function object_count(Definition_Kind $kind, string $slug): int
    {
        $db = $this->db();
        if ('' === $slug || null === $db) {
            return 0;
        }
        $count = match ($kind) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for a delete preview.
            Definition_Kind::Post_Type => $db->get_var((string) $db->prepare("SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status <> 'auto-draft'", $db->posts, $slug)),
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a count for a delete preview.
            Definition_Kind::Taxonomy  => $db->get_var((string) $db->prepare('SELECT COUNT(*) FROM %i WHERE taxonomy = %s', $db->term_taxonomy, $slug)),
            Definition_Kind::Meta_Box  => 0,
        };
        return is_numeric($count) ? (int) $count : 0;
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        $engine  = $this->engine();
        $modules = [];
        $manager = null !== $engine && isset($engine->modules) && is_object($engine->modules) ? $engine->modules : null;
        if (null !== $manager && method_exists($manager, 'get_active_modules')) {
            foreach ((array) $manager->get_active_modules() as $module) {
                if (is_scalar($module)) {
                    $modules[] = (string) $module;
                }
            }
        }
        $misc     = get_option('jet-engine-misc-settings', []);
        $features = is_array($misc) && array_key_exists('enable_features_api', $misc) ? $misc['enable_features_api'] : true;
        // JetEngine 3.9 keeps its version on the instance (get_version()); it defines no constant.
        $version  = null !== $engine && method_exists($engine, 'get_version') ? $engine->get_version() : null;

        return [
            'version'          => is_scalar($version) ? (string) $version : null,
            'components'       => [
                'post_types' => $this->available(Definition_Kind::Post_Type),
                'taxonomies' => $this->available(Definition_Kind::Taxonomy),
                'meta_boxes' => $this->available(Definition_Kind::Meta_Box),
            ],
            'active_modules'   => $modules,
            // JetEngine 3.9's own create-only MCP tools (core/mcp-tools): on unless switched off.
            'own_features_api' => filter_var($features, FILTER_VALIDATE_BOOLEAN),
            'counts'           => [
                'post_types' => count($this->raw_all(Definition_Kind::Post_Type)),
                'taxonomies' => count($this->raw_all(Definition_Kind::Taxonomy)),
                'meta_boxes' => count($this->raw_all(Definition_Kind::Meta_Box)),
            ],
        ];
    }

    /** @return list<string> */
    public function field_types(): array
    {
        return self::FIELD_TYPES;
    }

    private function db(): ?\wpdb
    {
        global $wpdb;
        return $wpdb instanceof \wpdb ? $wpdb : null;
    }

    private function engine(): ?object
    {
        if (! function_exists('jet_engine')) {
            return null;
        }
        $engine = jet_engine();
        return is_object($engine) ? $engine : null;
    }

    /** A kind's JetEngine data manager (->cpt->data and so on), or null while that component is off. */
    private function data_manager(Definition_Kind $kind): ?object
    {
        $engine = $this->engine();
        if (null === $engine) {
            return null;
        }
        $component = match ($kind) {
            Definition_Kind::Post_Type => $engine->cpt ?? null,
            Definition_Kind::Taxonomy  => $engine->taxonomies ?? null,
            Definition_Kind::Meta_Box  => $engine->meta_boxes ?? null,
        };
        $data = is_object($component) ? ($component->data ?? null) : null;
        return is_object($data) ? $data : null;
    }

    private function table_name(string $table): ?string
    {
        $tables = 'Jet_Engine_DB::tables';
        if (! is_callable($tables)) {
            return null;
        }
        $name = $tables($table, 'name');
        return is_string($name) && '' !== $name ? $name : null;
    }

    /** @return array<array-key, mixed> */
    private function meta_box_option(): array
    {
        $db = $this->db();
        if (null === $db) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read as stored now, not from this request's options cache.
        $value = $db->get_var((string) $db->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $db->options, self::META_BOX_OPTION));
        $value = is_string($value) ? maybe_unserialize($value) : [];
        return is_array($value) ? $value : [];
    }

    /** Drop JetEngine's in-request copies after a write, so the next read sees the table. */
    private function reset_caches(Definition_Kind $kind): void
    {
        $engine = $this->engine();
        $db     = null !== $engine && isset($engine->db) && is_object($engine->db) ? $engine->db : null;
        if (null !== $db && property_exists($db, 'query_cache')) {
            $db->query_cache = [];
        }
        $data = $this->data_manager($kind);
        if (null !== $data && method_exists($data, 'reset_raw_cache')) {
            $data->reset_raw_cache();
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete(self::META_BOX_OPTION, 'options');
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private function string_keys(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[ (string) $key ] = $item;
        }
        return $out;
    }
}
