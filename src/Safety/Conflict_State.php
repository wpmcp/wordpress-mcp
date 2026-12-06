<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A comparable fingerprint of the state an undo would overwrite
 * (wpmcp-pro#225, #31): conflict-aware rollback compares the fingerprint an
 * operation left (the ledger's after_hash) with the object's fingerprint now.
 * Different means something changed the object since: a person in the
 * editor, another plugin, or a later WPMCP operation.
 *
 * Covered object types, and what their fingerprint reads:
 *
 * - post: the post row's content columns, every meta value and the term
 *   assignments, since a post undo writes all of them back. Left out: the
 *   columns core restamps on every save (post_modified, post_date of a
 *   draft, guid, comment_count, to_ping, pinged) and meta keys that are
 *   bookkeeping or caches regenerated on view (edit locks, generated CSS,
 *   element caches, oEmbed caches, the markers Elementor 4.x writes when it
 *   merely loads a document; VOLATILE_META, extendable through the
 *   wpmcp_conflict_volatile_meta filter). A change to them is not a
 *   conflict: a conflict means the undo would overwrite something someone
 *   changed, and nobody changes these. A real save of the content (the
 *   layout, page settings, any other meta) still is one.
 * - option: the option's stored value, read from the table.
 *
 * Every other type has no fingerprint (null): its undo is reported as
 * "unchecked", never as conflict-free.
 *
 * The fingerprint before the write is kept too (before_hash): an object that
 * is already back at that state loses nothing to the undo, so it is no
 * conflict whatever happened in between.
 */
final class Conflict_State
{
    /** Object types with a fingerprint. */
    public const TYPES = [ 'post', 'option' ];

    /** Post columns a post undo writes back and a person can change. */
    private const POST_COLUMNS = [
        'post_author', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status',
        'comment_status', 'ping_status', 'post_password', 'post_name', 'post_parent', 'menu_order',
        'post_type', 'post_mime_type', 'post_content_filtered',
    ];

    /** Meta keys (exact) and prefixes (ending in *) left out of a post fingerprint. */
    private const VOLATILE_META = [
        '_edit_lock', '_edit_last', '_encloseme', '_pingme', '_wp_old_slug', '_wp_old_date',
        '_elementor_css', '_elementor_element_cache', '_elementor_page_assets*', '_elementor_screenshot*',
        '_elementor_inline_svg', '_oembed_*', '_thumbnail_id_preview',
        // Block suite stylesheets and caches their plugins rebuild on a view.
        '_themeisle_gutenberg_block_stylesheet', '_themeisle_gutenberg_block_styles', '_eb_reusable_block_ids',
        '_uag_page_assets', '_uag_css_file_name', '_uag_js_file_name', 'stackable_optimized_css', 'stackable_optimized_css_raw',
        // Elementor 4.x writes these on a read, on documents nobody edits
        // (opening the editor on one page loads others, wpmcp-pro#284): the
        // prop type migration marker and the global class usage index flag.
        '_elementor_migrations_state_*', '_elementor_global_class_usage_indexed*',
    ];

    /**
     * Volatile keys that vouch for the content they sit beside: Elementor
     * skips its prop type migrations while `_elementor_migrations_state_*`
     * matches the running version, and trusts the global class index while
     * the usage flag is set. A post undo neither keeps nor restores them, it
     * drops them, so Elementor checks the restored content again on its next
     * load (what Elementor does itself after an import). Keeping the current
     * marker would let Elementor skip migrating an older layout the undo
     * brought back; restoring a stale one is no better.
     */
    private const LOAD_MARKERS = [ '_elementor_migrations_state_*', '_elementor_global_class_usage_indexed*' ];

    public static function supports(string $object_type): bool
    {
        return in_array($object_type, self::TYPES, true);
    }

    /**
     * The object's fingerprint now, read fresh (caches dropped first), or
     * null for a type without one.
     */
    public static function fingerprint(string $object_type, mixed $object_id): ?string
    {
        if ('post' === $object_type && is_numeric($object_id)) {
            return self::post((int) $object_id);
        }
        if ('option' === $object_type && is_string($object_id) && '' !== $object_id) {
            return self::option($object_id);
        }

        return null;
    }

    private static function post(int $post_id): string
    {
        clean_post_cache($post_id);
        wp_cache_delete($post_id, 'post_meta');

        $row = get_post($post_id, ARRAY_A);
        if (! is_array($row)) {
            return hash('sha256', 'absent');
        }

        $columns = [];
        foreach (self::POST_COLUMNS as $column) {
            $columns[ $column ] = self::text($row[ $column ] ?? '');
        }

        $meta   = [];
        $stored = get_post_meta($post_id);
        foreach (is_array($stored) ? $stored : [] as $key => $values) {
            $key = (string) $key;
            if (self::is_volatile($key)) {
                continue;
            }
            $meta[ $key ] = array_map(static fn (mixed $value): string => self::text($value), is_array($values) ? $values : [ $values ]);
        }
        ksort($meta, SORT_STRING);

        $terms = [];
        foreach (get_object_taxonomies(self::text($row['post_type'] ?? '')) as $taxonomy) {
            $ids = wp_get_object_terms($post_id, $taxonomy, [ 'fields' => 'ids', 'update_term_meta_cache' => false ]);
            if (! is_array($ids) || [] === $ids) {
                continue;
            }
            $ids = array_map('intval', $ids);
            sort($ids);
            $terms[ $taxonomy ] = $ids;
        }
        ksort($terms, SORT_STRING);

        return hash('sha256', (string) wp_json_encode([ $columns, $meta, $terms ]));
    }

    private static function option(string $name): string
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb) {
            return hash('sha256', 'unknown');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the conflict check must see the row as other processes left it, not this request's options cache.
        $value = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, $name));

        return hash('sha256', null === $value ? 'absent' : 'value:' . self::text($value));
    }

    private static function is_volatile(string $key): bool
    {
        $volatile = apply_filters('wpmcp_conflict_volatile_meta', self::VOLATILE_META);

        return self::matches($key, is_array($volatile) ? $volatile : self::VOLATILE_META);
    }

    /**
     * The snapshotted post meta a post undo writes back: every key but the
     * LOAD_MARKERS, which the undo drops instead (the restore purges keys
     * missing from what this returns).
     *
     * @param array<array-key, mixed> $meta
     * @return array<array-key, mixed>
     */
    public static function restorable_meta(array $meta): array
    {
        return array_filter($meta, static fn (mixed $key): bool => ! self::matches((string) $key, self::LOAD_MARKERS), ARRAY_FILTER_USE_KEY);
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

    /**
     * Record on the operation's ledger row the fingerprint its write left
     * (and, when given, the one it found), so a later undo can tell whether
     * anything changed the object since. A no-op for a type without one.
     */
    public static function record_after(string $operation_id, string $object_type, mixed $object_id, ?string $fingerprint = null, ?string $before = null): void
    {
        $fingerprint ??= self::fingerprint($object_type, $object_id);
        if (null !== $fingerprint) {
            Snapshot_Store::set_after_hash($operation_id, $fingerprint, $before);
        }
    }
}
