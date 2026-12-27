<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What an undo would overwrite, and whether anyone changed it since
 * (wpmcp-pro#225, #31, #284, #286).
 *
 * A conflict means the undo would overwrite something someone changed. So
 * each undo point records its restoration footprint: the parts of its object
 * its write changed, as scope keys, each with a hash of the value the write
 * left (the scope, kept in the snapshot under SCOPE_KEY, format version
 * SCOPE_VERSION). A later undo compares those hashes with the object now, and
 * restores only those parts. Anything outside the footprint is neither
 * compared nor restored, so a later, unrelated change (an SEO field, a
 * regenerated stylesheet, a table added beside the one undone) is kept.
 *
 * Scope keys:
 *
 * - post: `post` (it exists, its type, whether it is in the trash: always
 *   compared, so a deleted or replaced target is a conflict), `col:<column>`
 *   for the content columns of POST_COLUMNS, `meta:<key>` for a meta key
 *   (an absent key and an empty one differ, so deleting a key the write set
 *   is a conflict), `terms:<taxonomy>`. The footprint is every one of these
 *   whose value the write changed, found by comparing the snapshot with the
 *   post right after the write. Meta keys in VOLATILE_META (bookkeeping and
 *   caches regenerated on a view or a save: edit locks, generated CSS,
 *   element caches, Elementor 4.x load markers) are never in a footprint,
 *   so they are never compared and never restored backward (restore_plan()).
 *   VOLATILE_META is a code filter, wpmcp_conflict_volatile_meta, and never
 *   read from an option, so an agent's option write cannot widen it.
 * - option: `option`, the whole stored value; or, for an option holding
 *   independent entries, `entry:<id>` for each entry the write touched, as
 *   the integration that owns the option declares them through the
 *   wpmcp_conflict_option_entries filter, with each entry's value read
 *   through wpmcp_conflict_option_entry (TablePress's table id map,
 *   wpmcp-pro#286). The integration's restore narrows to the same entries,
 *   and keeps anything shared (TablePress's last_id) safe on its own.
 *
 * - plugin_table_rows, for the kinds in ROW_KINDS only: `rows`, every
 *   captured row as it is stored now (the rows the undo would put back,
 *   rows a create added included). A row someone edited, added or removed
 *   under the captured ids since is a conflict. Other kinds keep no
 *   fingerprint and stay unchecked, as before.
 * - term, user, comment (wordpress-mcp#1914): the type's own name (it exists,
 *   always compared), `col:<column>`, `meta:<key>`, for what the write changed.
 * - redirect, CRM rows, Amelia rows (wordpress-mcp#1915): the same, with the
 *   parts Row_Parts names; WooCommerce orders, webhooks, zones, tax rates,
 *   bookings and memberships (wordpress-mcp#1918) with those of Store_Parts.
 *
 * Undo points recorded before scopes existed carry only a whole-object
 * fingerprint (after_hash, format 1) or none (released 2.0.x). Format 1 is
 * compared with legacy_fingerprint(), the exact format-1 algorithm, and
 * restores the whole object as it did; none is reported as unchecked. Neither
 * is ever compared against a scope.
 *
 * The editor lock is not part of any of this: a post another user is
 * editing refuses the undo before anything is compared (Edit_Lock).
 * @api pro
 */
final class Conflict_State
{
    /**
     * Object types with a fingerprint.
     *
     * @api pro
     */
    public const TYPES = [ 'post', 'option', ...self::PART_TYPES ];

    /**
     * The types of TYPES whose undo points had no scope before
     * wordpress-mcp#1914 and #1915. One without a scope is checked through the undo
     * ledger instead (Rollback_Conflicts::ledger_entry()).
     */
    public const PART_TYPES = [ 'term', 'user', 'comment', ...Row_Parts::TYPES, ...Store_Parts::TYPES ];

    /**
     * Term, user and comment parts that change without anybody editing the
     * object, never compared and left as they are by an undo.
     */
    private const VOLATILE_PARTS = [
        'term'    => [ 'col:count', 'meta:product_count_*' ],
        'user'    => [
            'meta:session_tokens', 'meta:_application_passwords', 'meta:last_update', 'meta:wc_last_active',
            'meta:_woocommerce_persistent_cart_*', 'meta:community-events-location',
        ],
        'comment' => [ 'col:comment_karma' ],
    ];

    /**
     * The snapshot data key holding an undo point's scope.
     *
     * @api pro
     */
    public const SCOPE_KEY = 'conflict_scope';

    /**
     * The scope format version.
     *
     * @api pro
     */
    public const SCOPE_VERSION = 2;

    /**
     * The snapshot data key a rollback sets to the scope keys a post restore is limited to.
     *
     * @api pro
     */
    public const RESTORE_KEYS = 'restore_keys';

    /** Post columns a post undo writes back and a person can change. */
    private const POST_COLUMNS = [
        'post_author', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status',
        'comment_status', 'ping_status', 'post_password', 'post_name', 'post_parent', 'menu_order',
        'post_type', 'post_mime_type', 'post_content_filtered',
    ];

    /**
     * Scope keys WooCommerce works out from orders, variations and stock, and
     * an image's sizes, which optimizers rebuild, so a change of one is nobody's edit (left_by_creation()).
     */
    private const DERIVED_KEYS = [
        'meta:_price', 'meta:_stock', 'meta:_stock_status', 'meta:total_sales', 'meta:_product_version', 'meta:_product_attributes',
        'meta:_wc_*', 'meta:_usage_count', 'meta:_used_by', 'terms:product_visibility', 'meta:_wp_attachment_metadata',
    ];

    /** Meta keys (exact) and prefixes (ending in *) never compared and never restored backward. */
    private const VOLATILE_META = [
        '_edit_lock', '_edit_last', '_encloseme', '_pingme',
        '_elementor_css', '_elementor_element_cache', '_elementor_page_assets*', '_elementor_screenshot*',
        '_elementor_inline_svg', '_oembed_*', '_thumbnail_id_preview',
        // Block suite stylesheets and caches their plugins rebuild on a view.
        '_themeisle_gutenberg_block_stylesheet', '_themeisle_gutenberg_block_styles', '_eb_reusable_block_ids',
        '_uag_page_assets', '_uag_css_file_name', '_uag_js_file_name', 'stackable_optimized_css', 'stackable_optimized_css_raw',
        // Elementor 4.x writes these on a read, on documents nobody edits
        // (opening the editor on one page loads others, wpmcp-pro#284): the
        // prop type migration marker and the global class usage index flag.
        '_elementor_migrations_state_*', '_elementor_global_class_usage_indexed*',
        // Cornerstone's generated styles: its save deletes them and the next
        // page view stores them again (wpmcp-pro#1158).
        '_cs_generated_tss', '_cs_generated_styles',
    ];

    /**
     * The volatile keys a post undo deletes, an explicit list (never a
     * filter, never a prefix family): caches and markers of the restored
     * document itself that their owner rebuilds from the restored content.
     * Deleting one is a write, so only keys whose owner is known to
     * regenerate them on the next load are here. Every other volatile key
     * (bookkeeping such as the edit lock, a key the filter adds, an
     * unrecognized key a volatile prefix matches) keeps what it holds now.
     * Only the restored post's own meta is ever touched: no option and no
     * other post's meta.
     */
    private const DROPPED_ON_UNDO = [
        '_elementor_css', '_elementor_element_cache', '_elementor_page_assets', '_elementor_inline_svg',
        '_elementor_screenshot', '_elementor_screenshot_failed',
        // Elementor 4.x global classes: the per-document usage index flags
        // (Global_Classes_Relations rebuilds them on the next read).
        '_elementor_global_class_usage_indexed', '_elementor_global_class_usage_indexed_preview',
        '_themeisle_gutenberg_block_stylesheet', '_themeisle_gutenberg_block_styles', '_eb_reusable_block_ids',
        '_uag_page_assets', '_uag_css_file_name', '_uag_js_file_name', 'stackable_optimized_css', 'stackable_optimized_css_raw',
        '_cs_generated_tss', '_cs_generated_styles',
    ];

    /**
     * The meta keys Elementor 4.x runs prop type migrations on, per
     * document (Migrations_Orchestrator::migrate() callers). Each has a
     * per-document marker, `_elementor_migrations_state_` plus the first 4
     * hex digits of md5(key) (Migrations_Cache::get_cache_meta_key()); a
     * post undo deletes exactly these markers, so Elementor migrates the
     * restored data again on its next load instead of trusting a marker
     * written for the data the undo replaced. Elementor's site-wide
     * migration state (options) and every other document's markers are
     * never touched.
     */
    private const ELEMENTOR_MIGRATED_META = [
        '_elementor_data', '_elementor_default_style_data', '_elementor_global_class_data', '_elementor_global_class_data_preview',
    ];

    /** The format-1 volatile list, frozen: legacy_fingerprint() must hash exactly as format 1 did. */
    private const LEGACY_VOLATILE_META = [
        '_edit_lock', '_edit_last', '_encloseme', '_pingme', '_wp_old_slug', '_wp_old_date',
        '_elementor_css', '_elementor_element_cache', '_elementor_page_assets*', '_elementor_screenshot*',
        '_elementor_inline_svg', '_oembed_*', '_thumbnail_id_preview',
        '_themeisle_gutenberg_block_stylesheet', '_themeisle_gutenberg_block_styles', '_eb_reusable_block_ids',
        '_uag_page_assets', '_uag_css_file_name', '_uag_js_file_name', 'stackable_optimized_css', 'stackable_optimized_css_raw',
    ];

    /**
     * Plugin table row kinds with a fingerprint (Plugin_Table_Rows_Snapshot kinds).
     *
     * @api pro
     */
    public const ROW_KINDS = [ 'jet_engine' ];

    /**
     * Whether this object has a fingerprint. A plugin_table_rows target has
     * one only for a kind in ROW_KINDS, so $object_id is needed for it.
     * @api pro
     */
    public static function supports(string $object_type, mixed $object_id = null): bool
    {
        if (Plugin_Table_Rows_Snapshot::TYPE === $object_type) {
            return is_string($object_id) && in_array(Plugin_Table_Rows_Snapshot::parse($object_id)['kind'], self::ROW_KINDS, true);
        }
        return in_array($object_type, self::TYPES, true);
    }

    /**
     * The hash of a row set: the captured rows of a plugin_table_rows key,
     * as stored now (absent: null), or as a snapshot's before-image.
     *
     * @param array<array-key, mixed>|null $rows
     */
    private static function rows_hash(?array $rows): string
    {
        if (null === $rows) {
            return hash('sha256', 'absent');
        }
        $normal = [];
        foreach ($rows as $row) {
            $row = self::map($row);
            ksort($row, SORT_STRING);
            $normal[] = array_map(static fn (mixed $v): ?string => null === $v ? null : self::text($v), $row);
        }
        return hash('sha256', 'rows:' . (string) wp_json_encode($normal));
    }

    /** @return array<array-key, mixed>|null the rows of a key now, or null when its table is gone. */
    private static function rows_now(string $key): ?array
    {
        $data = self::map(Plugin_Table_Rows_Snapshot::capture($key)['data'] ?? []);
        return true !== ($data['table_exists'] ?? false) ? null : self::map($data['rows'] ?? []);
    }

    /**
     * The object's whole-object fingerprint now (format 1 with the current
     * volatile list), read fresh, or null for a type without one. Used where
     * a write checks its own object between two moments (Safe_Mutation's
     * recovery), never to compare against an undo point's scope.
     * @api pro
     */
    public static function fingerprint(string $object_type, mixed $object_id): ?string
    {
        return self::whole($object_type, $object_id, null);
    }

    /**
     * The format-1 fingerprint, exactly as format-1 undo points recorded it.
     *
     * @api pro
     */
    public static function legacy_fingerprint(string $object_type, mixed $object_id): ?string
    {
        return self::whole($object_type, $object_id, self::LEGACY_VOLATILE_META);
    }

    /** @param array<int, string>|null $volatile null: the current (filtered) list. */
    private static function whole(string $object_type, mixed $object_id, ?array $volatile): ?string
    {
        if ('post' === $object_type && is_numeric($object_id)) {
            $state = self::post_state((int) $object_id, $volatile);
            if (null === $state) {
                return hash('sha256', 'absent');
            }
            return hash('sha256', (string) wp_json_encode([ $state['columns'], $state['meta'], $state['terms'] ]));
        }
        if ('option' === $object_type && is_string($object_id) && '' !== $object_id) {
            $value = self::option_raw($object_id);
            return hash('sha256', null === $value ? 'absent' : 'value:' . self::text($value));
        }
        if (in_array($object_type, self::PART_TYPES, true)) {
            $parts = self::parts_now($object_type, $object_id);
            return hash('sha256', null === $parts ? 'absent' : (string) wp_json_encode($parts));
        }
        if (self::supports($object_type, $object_id) && is_string($object_id)) {
            return self::rows_hash(self::rows_now($object_id));
        }

        return null;
    }

    /**
     * A term, user or comment snapshot as scope key => stored value, or null
     * when it holds no object.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, mixed>|null
     */
    private static function parts(string $type, array $data): ?array
    {
        if (in_array($type, Row_Parts::TYPES, true)) {
            return Row_Parts::of($type, $data);
        }
        if (in_array($type, Store_Parts::TYPES, true)) {
            return Store_Parts::of($type, $data);
        }
        $row = $data[ [ 'term' => 'term', 'user' => 'fields', 'comment' => 'comment' ][ $type ] ?? '' ] ?? null;
        if (! is_array($row) || [] === $row) {
            return null;
        }
        if ('term' === $type) {
            $row = array_intersect_key($row, array_flip([ 'name', 'slug', 'description', 'parent' ]));
        }
        $parts = [];
        foreach ($row as $column => $value) {
            $parts[ 'col:' . $column ] = is_scalar($value) ? (string) $value : $value;
        }
        foreach (self::map($data['meta'] ?? []) as $key => $values) {
            $parts[ 'meta:' . $key ] = $values;
        }
        $volatile = self::VOLATILE_PARTS[ $type ] ?? [];
        $parts    = array_filter($parts, static fn (string $key): bool => ! self::matches($key, $volatile), ARRAY_FILTER_USE_KEY);
        ksort($parts, SORT_STRING);

        return $parts;
    }

    /** @return array<string, mixed>|null */
    private static function parts_now(string $type, mixed $object_id): ?array
    {
        if (! is_int($object_id) && ! is_string($object_id)) {
            return null;
        }
        // Read past the object cache, as posts are.
        if ('user' === $type) {
            wp_cache_delete((int) $object_id, 'users');
            wp_cache_delete((int) $object_id, 'user_meta');
        } elseif ('comment' === $type) {
            wp_cache_delete((int) $object_id, 'comment');
            wp_cache_delete((int) $object_id, 'comment_meta');
        }

        return self::parts($type, self::map(Snapshot::capture($type, $object_id)['data'] ?? []));
    }

    /**
     * @param array<string, mixed>|null $parts
     * @param array<int, string>        $keys
     * @return array<string, string>
     */
    private static function part_hashes(string $type, ?array $parts, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[ $key ] = hash('sha256', null === $parts ? 'absent' : (string) wp_json_encode([ $key, $type === $key ? 'exists' : $parts[ $key ] ?? null ]));
        }

        return $out;
    }

    /**
     * The scope keys a term, user or comment write changed, its type first.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @return array<int, string>
     */
    private static function part_footprint(string $type, ?array $before, ?array $after): array
    {
        // Rows that are gone are one fact, however many they were.
        if (null === $after && in_array($type, Row_Parts::TYPES, true)) {
            return [ $type ];
        }
        $keys = array_keys(($before ?? []) + ($after ?? []));
        $was  = self::part_hashes($type, $before, $keys);
        $now  = self::part_hashes($type, $after, $keys);

        return array_merge([ $type ], array_values(array_filter($keys, static fn (string $key): bool => $was[ $key ] !== $now[ $key ])));
    }

    /**
     * What a creation left: every part of the new object, hashed, less what
     * the site works out by itself (DERIVED_KEYS). Compared before the object is taken away
     * again (Rollback_Conflicts::creation_entry()).
     *
     * @return array<string, string>
     */
    public static function left_by_creation(string $type, int $id): array
    {
        $keys = 'post' === $type
            ? self::post_footprint(null, self::post_state($id))
            : self::part_footprint($type, null, self::parts_now($type, $id));

        return self::current($type, $id, array_values(array_filter($keys, static fn (string $key): bool => ! self::matches($key, self::DERIVED_KEYS))));
    }

    /**
     * The expected hashes an undo still has to find: Row_Parts::less_removed().
     *
     * @param array<string, string> $expected
     * @return array<string, string>
     */
    public static function still_expected(string $type, mixed $object_id, array $expected): array
    {
        return in_array($type, Row_Parts::TYPES, true) ? Row_Parts::less_removed($type, $expected, self::parts_now($type, $object_id)) : $expected;
    }

    /**
     * A term, user or comment snapshot whose parts outside $keys hold what
     * the object holds now, so its restore changes nothing else. Unchanged
     * when either of them has no object: that restore creates or deletes it.
     *
     * @param array<array-key, mixed> $snapshot
     * @param array<int, string>      $keys
     * @return array<array-key, mixed>
     */
    public static function limited_to(array $snapshot, array $keys): array
    {
        $type = self::text($snapshot['object_type'] ?? '');
        $data = self::map($snapshot['data'] ?? []);
        $id   = $snapshot['object_id'] ?? null;
        if (! in_array($type, self::PART_TYPES, true) || (! is_int($id) && ! is_string($id)) || null === self::parts($type, $data)) {
            return $snapshot;
        }
        $now = self::map(Snapshot::capture($type, $id)['data'] ?? []);
        if (null === self::parts($type, $now)) {
            return $snapshot;
        }
        if (in_array($type, Row_Parts::TYPES, true)) {
            $snapshot['data'] = Row_Parts::limited($type, $data, $now, $keys);
            return $snapshot;
        }
        if (in_array($type, Store_Parts::TYPES, true)) {
            $snapshot['data'] = Store_Parts::limited($type, $data, $now, $keys);
            return $snapshot;
        }
        $row_key = [ 'term' => 'term', 'user' => 'fields', 'comment' => 'comment' ][ $type ];
        foreach ([ $row_key => 'col:', 'meta' => 'meta:' ] as $part => $prefix) {
            $then    = self::map($data[ $part ] ?? []);
            $current = self::map($now[ $part ] ?? []);
            foreach (array_keys($then + $current) as $name) {
                // Login credentials and roles follow the user restore's own rules.
                if (in_array($prefix . $name, $keys, true) || ('user' === $type && 1 === preg_match('/^(session_tokens|_application_passwords|.*(capabilities|user_level))$/', (string) $name))) {
                    continue;
                }
                if (array_key_exists($name, $current)) {
                    $then[ $name ] = $current[ $name ];
                } else {
                    unset($then[ $name ]);
                }
            }
            $data[ $part ] = $then;
        }
        $snapshot['data'] = $data;

        return $snapshot;
    }

    /**
     * A post as comparable parts, read fresh, or null when it does not exist.
     *
     * @param array<int, string>|null $volatile
     * @return array{columns: array<string, string>, meta: array<string, array<int, string>>, terms: array<string, array<int, int>>, guard: array<int, mixed>}|null
     */
    private static function post_state(int $post_id, ?array $volatile = null): ?array
    {
        clean_post_cache($post_id);
        wp_cache_delete($post_id, 'post_meta');

        $row = get_post($post_id, ARRAY_A);
        if (! is_array($row)) {
            return null;
        }
        $terms = [];
        foreach (get_object_taxonomies(self::text($row['post_type'] ?? '')) as $taxonomy) {
            $ids = wp_get_object_terms($post_id, $taxonomy, [ 'fields' => 'ids', 'update_term_meta_cache' => false ]);
            if (is_array($ids)) {
                $terms[ $taxonomy ] = $ids;
            }
        }

        return self::normalize_post($row, get_post_meta($post_id), $terms, $volatile);
    }

    /**
     * A post snapshot's before-image as comparable parts, or null when the
     * post did not exist.
     *
     * @param array<array-key, mixed> $data
     * @return array{columns: array<string, string>, meta: array<string, array<int, string>>, terms: array<string, array<int, int>>, guard: array<int, mixed>}|null
     */
    private static function snapshot_post_state(array $data): ?array
    {
        if (! is_array($data['post'] ?? null)) {
            return null;
        }

        return self::normalize_post($data['post'], $data['meta'] ?? [], is_array($data['terms'] ?? null) ? $data['terms'] : [], null);
    }

    /**
     * @param array<array-key, mixed>      $row
     * @param array<array-key, mixed>      $stored_terms
     * @param array<int, string>|null      $volatile
     * @return array{columns: array<string, string>, meta: array<string, array<int, string>>, terms: array<string, array<int, int>>, guard: array<int, mixed>}
     */
    private static function normalize_post(array $row, mixed $stored_meta, array $stored_terms, ?array $volatile): array
    {
        $columns = [];
        foreach (self::POST_COLUMNS as $column) {
            $columns[ $column ] = self::text($row[ $column ] ?? '');
        }

        $meta = [];
        foreach (is_array($stored_meta) ? $stored_meta : [] as $key => $values) {
            $key = (string) $key;
            if (null === $volatile ? self::is_volatile($key) : self::matches($key, $volatile)) {
                continue;
            }
            $meta[ $key ] = array_values(array_map(static fn (mixed $value): string => self::text($value), is_array($values) ? $values : [ $values ]));
        }
        ksort($meta, SORT_STRING);

        $terms = [];
        foreach ($stored_terms as $taxonomy => $ids) {
            $ids = array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, is_array($ids) ? $ids : []);
            if ([] === $ids) {
                continue;
            }
            sort($ids);
            $terms[ (string) $taxonomy ] = $ids;
        }
        ksort($terms, SORT_STRING);

        return [
            'columns' => $columns,
            'meta'    => $meta,
            'terms'   => $terms,
            'guard'   => [ true, $columns['post_type'], 'trash' === $columns['post_status'] ],
        ];
    }

    /**
     * The value of one scope key in a post state (null state: the post does
     * not exist), as a hash. An absent meta key hashes differently from an
     * empty one.
     *
     * @param array<string, mixed>|null $state
     */
    private static function post_key_hash(?array $state, string $key): string
    {
        if (null === $state) {
            return hash('sha256', 'absent');
        }
        [ $kind, $name ] = array_pad(explode(':', $key, 2), 2, '');
        $value = match ($kind) {
            'post'  => $state['guard'],
            'col'   => self::map($state['columns'])[ $name ] ?? null,
            'meta'  => self::map($state['meta'])[ $name ] ?? null,
            'terms' => self::map($state['terms'])[ $name ] ?? [],
            default => null,
        };

        return hash('sha256', (string) wp_json_encode([ $key, $value ]));
    }

    /**
     * The scope keys whose value differs between a post's before-image and
     * its state now: what a write changed. Always includes `post`.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @return array<int, string>
     */
    private static function post_footprint(?array $before, ?array $after): array
    {
        $keys = [ 'post' ];
        if (null === $before || null === $after) {
            // A creation or a deletion: the whole post is the footprint.
            $state = $after ?? $before ?? [];
            foreach (self::POST_COLUMNS as $column) {
                $keys[] = 'col:' . $column;
            }
            foreach (array_keys(self::map($state['meta'] ?? [])) as $meta_key) {
                $keys[] = 'meta:' . $meta_key;
            }
            foreach (array_keys(self::map($state['terms'] ?? [])) as $taxonomy) {
                $keys[] = 'terms:' . $taxonomy;
            }
            return $keys;
        }
        $candidates = [];
        foreach (self::POST_COLUMNS as $column) {
            $candidates[] = 'col:' . $column;
        }
        foreach (array_unique(array_merge(array_keys(self::map($before['meta'])), array_keys(self::map($after['meta'])))) as $meta_key) {
            $candidates[] = 'meta:' . $meta_key;
        }
        foreach (array_unique(array_merge(array_keys(self::map($before['terms'])), array_keys(self::map($after['terms'])))) as $taxonomy) {
            $candidates[] = 'terms:' . $taxonomy;
        }
        foreach ($candidates as $key) {
            if (self::post_key_hash($before, $key) !== self::post_key_hash($after, $key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The entries of an option an integration declared for this undo point,
     * or null for the whole option.
     *
     * @param array<array-key, mixed> $data The snapshot data.
     * @return array<int, string>|null
     */
    private static function option_entries(string $name, array $data): ?array
    {
        /**
         * Filter: the entries of a shared option an undo point covers, or
         * null for the whole option. An integration that keeps independent
         * entries in one option (TablePress's table id map) returns the
         * entries the write touched, and must restore only those.
         *
         * @param array<int, string>|null $entries
         * @param string                  $name The option name.
         * @param array                   $data The option snapshot's data.
         */
        $entries = apply_filters('wpmcp_conflict_option_entries', null, $name, $data);
        if (! is_array($entries)) {
            return null;
        }

        return array_values(array_unique(array_map(static fn (mixed $e): string => self::text($e), $entries)));
    }

    private static function option_key_hash(string $name, string $key, mixed $raw): string
    {
        if ('option' === $key) {
            return hash('sha256', null === $raw ? 'absent' : 'value:' . self::text($raw));
        }
        $entry = substr($key, strlen('entry:'));
        /**
         * Filter: the value of one entry of a shared option (see
         * wpmcp_conflict_option_entries), null when it has none.
         *
         * @param mixed  $value
         * @param string $name  The option name.
         * @param string $entry The entry id.
         * @param mixed  $raw   The option's stored value (null when absent).
         */
        $value = apply_filters('wpmcp_conflict_option_entry', null, $name, $entry, $raw);

        return hash('sha256', (string) wp_json_encode([ $key, $value ]));
    }

    /** The option's stored value, read from the table (null when absent). */
    private static function option_raw(string $name): ?string
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the conflict check must see the row as other processes left it, not this request's options cache.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name));

        return null === $value ? null : self::text($value);
    }

    /**
     * The hashes of these scope keys on the object now.
     *
     * @param array<int, string> $keys
     * @return array<string, string>
     * @api pro
     */
    public static function current(string $object_type, mixed $object_id, array $keys): array
    {
        $out = [];
        if ('post' === $object_type && is_numeric($object_id)) {
            $state = self::post_state((int) $object_id);
            foreach ($keys as $key) {
                $out[ $key ] = self::post_key_hash($state, $key);
            }
        } elseif ('option' === $object_type && is_string($object_id)) {
            $raw = self::option_raw($object_id);
            foreach ($keys as $key) {
                $out[ $key ] = self::option_key_hash($object_id, $key, $raw);
            }
        } elseif (in_array($object_type, self::PART_TYPES, true)) {
            $out = self::part_hashes($object_type, self::parts_now($object_type, $object_id), $keys);
        } elseif (self::supports($object_type, $object_id) && is_string($object_id)) {
            $hash = self::rows_hash(self::rows_now($object_id));
            foreach ($keys as $key) {
                $out[ $key ] = $hash;
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * The hashes of these scope keys in a snapshot's before-image.
     *
     * @param array<array-key, mixed> $snapshot
     * @param array<int, string>      $keys
     * @return array<string, string>
     * @api pro
     */
    public static function before(array $snapshot, array $keys): array
    {
        $type = self::text($snapshot['object_type'] ?? '');
        $data = self::map($snapshot['data'] ?? []);
        $out  = [];
        if ('post' === $type) {
            $state = self::snapshot_post_state($data);
            foreach ($keys as $key) {
                $out[ $key ] = self::post_key_hash($state, $key);
            }
        } elseif ('option' === $type) {
            $name = self::text($data['name'] ?? $snapshot['object_id'] ?? '');
            $raw  = true === (bool) ($data['existed'] ?? false) ? self::text($data['value'] ?? '') : null;
            foreach ($keys as $key) {
                $out[ $key ] = self::option_key_hash($name, $key, $raw);
            }
        } elseif (in_array($type, self::PART_TYPES, true)) {
            $out = self::part_hashes($type, self::parts($type, $data), $keys);
        } elseif (Plugin_Table_Rows_Snapshot::TYPE === $type) {
            $hash = self::rows_hash(true !== ($data['table_exists'] ?? false) ? null : self::map($data['rows'] ?? []));
            foreach ($keys as $key) {
                $out[ $key ] = $hash;
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * An undo point's scope (key => hash of the value its write left), or
     * null when it has none (recorded before scopes, format 1 or none).
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<string, string>|null
     * @api pro
     */
    public static function scope(array $snapshot): ?array
    {
        $scope = self::map($snapshot['data'] ?? [])[ self::SCOPE_KEY ] ?? null;
        if (! is_array($scope) || self::SCOPE_VERSION !== ($scope['v'] ?? null) || ! is_array($scope['after'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($scope['after'] as $key => $hash) {
            $out[ (string) $key ] = self::text($hash);
        }

        return $out;
    }

    /**
     * A digest of a scope map, for reports and the ledger's 64 character
     * hash columns.
     *
     * @param array<string, string> $map
     * @api pro
     */
    public static function digest(array $map): string
    {
        ksort($map, SORT_STRING);

        return hash('sha256', 'v' . self::SCOPE_VERSION . ':' . (string) wp_json_encode($map));
    }

    /**
     * What an operation's write left, read now: its footprint with the
     * hashes of what it holds, or null when the undo point cannot be read
     * back (or the type has no fingerprint). Taken right after a write, so
     * record_after() can record that moment even when it runs later.
     *
     * @return array<string, string>|null
     * @api pro
     */
    public static function scope_now(string $operation_id, string $object_type, mixed $object_id): ?array
    {
        if (! self::supports($object_type, $object_id)) {
            return null;
        }
        $row      = Snapshot_Store::get_by_operation($operation_id);
        $snapshot = is_array($row['snapshot'] ?? null) ? $row['snapshot'] : null;
        if (null === $snapshot || self::text($snapshot['object_type'] ?? '') !== $object_type) {
            return null;
        }
        $data = self::map($snapshot['data'] ?? []);
        if ('post' === $object_type) {
            $keys = self::post_footprint(self::snapshot_post_state($data), self::post_state(is_numeric($object_id) ? (int) $object_id : 0));
        } elseif (in_array($object_type, self::PART_TYPES, true)) {
            if (in_array($object_type, Row_Parts::TYPES, true)) {
                // A create is re-keyed on the id the plugin assigned.
                $object_id = $snapshot['object_id'] ?? $object_id;
                if (Row_Parts::unknowable($object_type, $data)) {
                    return null;
                }
            }
            $now  = self::parts_now($object_type, $object_id);
            $keys = self::part_footprint($object_type, self::parts($object_type, $data), $now);
            $out  = self::part_hashes($object_type, $now, $keys);
            ksort($out, SORT_STRING);
            return $out;
        } elseif (Plugin_Table_Rows_Snapshot::TYPE === $object_type) {
            $keys = [ 'rows' ];
        } else {
            $entries = self::option_entries(self::text($object_id), $data);
            $keys    = null === $entries ? [ 'option' ] : array_map(static fn (string $e): string => 'entry:' . $e, $entries);
        }

        return self::current($object_type, $object_id, $keys);
    }

    /**
     * Record on an operation's undo point what its write left: the scope
     * (its footprint, with the hashes of what it left) in the snapshot, and
     * the scope's digests in the ledger's after_hash and before_hash. Called
     * right after the write, and again whenever the write's own follow-up
     * (a stylesheet refresh, the entries it touched) changes what it left.
     * $scope is what scope_now() returned at an earlier moment, to record
     * that moment instead of now. A no-op for a type without one.
     * $fingerprint and $before are the caller's whole-object fingerprints,
     * used only when the undo point cannot be read back.
     *
     * @param array<string, string>|null $scope
     * @api pro
     */
    public static function record_after(string $operation_id, string $object_type, mixed $object_id, ?string $fingerprint = null, ?string $before = null, ?array $scope = null): void
    {
        if (! self::supports($object_type, $object_id)) {
            return;
        }
        $after = $scope ?? self::scope_now($operation_id, $object_type, $object_id);
        $row   = null === $after ? null : Snapshot_Store::get_by_operation($operation_id);
        if (null === $after || ! is_array($row['snapshot'] ?? null)) {
            $fingerprint ??= self::fingerprint($object_type, $object_id);
            if (null !== $fingerprint) {
                Snapshot_Store::set_after_hash($operation_id, $fingerprint, $before);
            }
            return;
        }

        $snapshot                = $row['snapshot'];
        $data                    = self::map($snapshot['data'] ?? []);
        // Core empties a user's set-password key when the email changes. No
        // undo restores it, so the undo of the user's creation has to know
        // that this write did it, not a login (wordpress-mcp#1909). Noted
        // right after the write only, never by a later record.
        if ('user' === $object_type && true === ($data['had_key'] ?? null) && ! array_key_exists(self::SCOPE_KEY, $data) && is_numeric($object_id)) {
            clean_user_cache((int) $object_id);
            $user                = get_userdata((int) $object_id);
            $data['cleared_key'] = false !== $user && '' === $user->user_activation_key;
        }
        $data[ self::SCOPE_KEY ] = [ 'v' => self::SCOPE_VERSION, 'after' => $after ];
        $snapshot['data']        = $data;
        Snapshot_Store::update_snapshot($operation_id, $snapshot, self::text($row['object_ref'] ?? ''));
        Snapshot_Store::set_after_hash($operation_id, self::digest($after), self::digest(self::before($snapshot, array_map('strval', array_keys($after)))));
    }

    /**
     * The meta a post restore leaves: `restore`, every key it rewrites with
     * its values (in the snapshot's order, so an untouched post reads back
     * byte for byte), and `delete`, the keys it removes. A key in the
     * footprint ($keys; every non-volatile key when $keys is null, as an undo
     * point without a scope always did) gets the snapshot's values, or is
     * removed when the snapshot has none. A key outside it keeps what it
     * holds now, and one deleted since stays deleted. Volatile keys are never
     * written back: the caches and load markers of DROPPED_ON_UNDO and
     * ELEMENTOR_MIGRATED_META are removed so their owners rebuild them; any
     * other volatile key keeps what it holds now (dropped_on_undo()).
     *
     * @param array<array-key, mixed>  $snapshotted Meta in the snapshot.
     * @param array<array-key, mixed>  $current     Meta now.
     * @param array<int, string>|null  $keys        The scope keys the restore covers.
     * @return array{restore: array<string, mixed>, delete: array<int, string>}
     * @api pro
     */
    public static function restore_plan(array $snapshotted, array $current, ?array $keys): array
    {
        $restore = [];
        $names   = array_unique(array_merge(array_map('strval', array_keys($snapshotted)), array_map('strval', array_keys($current))));
        foreach ($names as $name) {
            $now = array_key_exists($name, $current);
            if (self::is_volatile($name)) {
                if ($now && ! self::dropped_on_undo($name)) {
                    $restore[ $name ] = $current[ $name ];
                }
                continue;
            }
            if (null === $keys || in_array('meta:' . $name, $keys, true)) {
                if (array_key_exists($name, $snapshotted)) {
                    $restore[ $name ] = $snapshotted[ $name ];
                }
                continue;
            }
            if ($now) {
                $restore[ $name ] = $current[ $name ];
            }
        }
        $delete = array_values(array_diff(array_map('strval', array_keys($current)), array_map('strval', array_keys($restore))));

        return [ 'restore' => $restore, 'delete' => $delete ];
    }

    /**
     * The post columns a scoped restore writes back: the snapshotted row with
     * every content column outside $keys taken from the post now.
     *
     * @param array<array-key, mixed> $snapshotted The snapshotted row.
     * @param array<array-key, mixed> $current     The row now.
     * @param array<int, string>      $keys
     * @return array<array-key, mixed>
     * @api pro
     */
    public static function scoped_columns(array $snapshotted, array $current, array $keys): array
    {
        foreach (self::POST_COLUMNS as $column) {
            if (! in_array('col:' . $column, $keys, true) && array_key_exists($column, $current)) {
                $snapshotted[ $column ] = $current[ $column ];
            }
        }

        return $snapshotted;
    }

    /**
     * Whether a scoped post restore covers this taxonomy.
     *
     * @param array<int, string>|null $keys
     * @api pro
     */
    public static function covers_terms(?array $keys, string $taxonomy): bool
    {
        return null === $keys || in_array('terms:' . $taxonomy, $keys, true);
    }

    /**
     * Whether a post undo deletes this volatile meta key of the restored
     * post: one of DROPPED_ON_UNDO, an Elementor migration marker of
     * ELEMENTOR_MIGRATED_META, or WordPress's own oEmbed cache of the post
     * (`_oembed_<md5>`, `_oembed_time_<md5>`).
     * @api pro
     */
    public static function dropped_on_undo(string $key): bool
    {
        if (in_array($key, self::DROPPED_ON_UNDO, true)) {
            return true;
        }
        foreach (self::ELEMENTOR_MIGRATED_META as $migrated) {
            if ('_elementor_migrations_state_' . substr(md5($migrated), 0, 4) === $key) {
                return true;
            }
        }

        return 1 === preg_match('/^_oembed_(time_)?[0-9a-f]{32}$/', $key);
    }

    /**
     * What restoring an undo point would change on its object now: the
     * scope keys whose value differs between the snapshot's before-image
     * and the object's current state (post: `post` when the post's
     * existence, type or trash state differs, then columns, meta and
     * terms; option: `option`). Describes the restore only; it says
     * nothing about who changed what since, and is never a fingerprint.
     *
     * @param array<array-key, mixed> $snapshot
     * @return array<int, string>
     * @api pro
     */
    public static function differences(array $snapshot, string $object_type, mixed $object_id): array
    {
        if ('post' === $object_type && is_numeric($object_id)) {
            $before = self::snapshot_post_state(self::map($snapshot['data'] ?? []));
            $now    = self::post_state((int) $object_id);
            $keys   = self::post_footprint($before, $now);
            return array_values(array_filter($keys, static fn (string $k): bool => self::post_key_hash($before, $k) !== self::post_key_hash($now, $k)));
        }
        if ('option' === $object_type && is_string($object_id) && '' !== $object_id) {
            return self::before($snapshot, [ 'option' ]) === self::current('option', $object_id, [ 'option' ]) ? [] : [ 'option' ];
        }
        if (in_array($object_type, self::PART_TYPES, true)) {
            $before = self::parts($object_type, self::map($snapshot['data'] ?? []));
            $now    = self::parts_now($object_type, $object_id);
            return array_values(array_filter(self::part_footprint($object_type, $before, $now), static fn (string $k): bool => $k !== $object_type || (null === $before) !== (null === $now)));
        }
        if (self::supports($object_type, $object_id)) {
            return self::before($snapshot, [ 'rows' ]) === self::current($object_type, $object_id, [ 'rows' ]) ? [] : [ 'rows' ];
        }

        return [];
    }

    /** @api pro */
    public static function is_volatile(string $key): bool
    {
        $volatile = apply_filters('wpmcp_conflict_volatile_meta', self::VOLATILE_META);

        return self::matches($key, is_array($volatile) ? $volatile : self::VOLATILE_META);
    }

    /** @param array<array-key, mixed> $patterns exact keys and prefixes ending in * */
    private static function matches(string $key, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            $pattern = self::text($pattern);
            if ('' === $pattern) {
                continue;
            }
            $matches = str_ends_with($pattern, '*') ? str_starts_with($key, substr($pattern, 0, -1)) : $key === $pattern;
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /** A scalar as text; '' for anything else. */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
