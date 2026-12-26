<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Tools\Content\Stage_First;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Live_Post_Guard for writes that name table rows, not posts: which
 * published post or page a row of wp_posts, wp_postmeta or
 * wp_term_relationships belongs to, before and after the write. Off with
 * Stage_First::covers_posts(), then nothing is read either.
 */
final class Live_Post_Rows
{
    /** What an object_id can name other than a post. A type not listed here may be a post type. */
    private const NOT_POSTS = [ 'link', 'user', 'comment' ];

    /**
     * A row tool is about to write. Asked before it decides whether the
     * write can be undone, and about every row the WHERE matches, not the
     * capped before-image: a write too large to capture is checked too.
     *
     * @param array<array-key, mixed> $where empty for an insert
     * @param array<array-key, mixed> $data  empty for a delete
     * @throws Post_Write_Refused
     */
    public static function assert_writable(string $table, array $where, array $data): void
    {
        if (null === self::column($table)) {
            return;
        }
        $data = array_change_key_case($data, CASE_LOWER);
        $rows = [] === $where ? [ $data ] : self::matching($table, $where);
        if ([] !== $where && [] !== $data) {
            foreach ($rows as $row) {
                // The row as it will be: it may move to a published post.
                $rows[] = array_merge($row, $data);
            }
        }
        $refusal = self::refusal($table, $rows);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }
    }

    /**
     * The refusal for writing these rows, or null.
     *
     * @param array<array-key, mixed> $rows
     */
    public static function refusal(string $table, array $rows): ?\WP_Error
    {
        $column = self::column($table);
        if (null === $column) {
            return null;
        }
        $answers = [];
        foreach ($rows as $row) {
            $row = is_array($row) ? array_change_key_case($row, CASE_LOWER) : [];
            $id  = $row[ $column ] ?? null;
            if (! is_scalar($id)) {
                continue;
            }
            // wpdb casts a number it knows the column of and MySQL rounds one it is given as text.
            foreach (array_unique([ (int) $id, (int) round((float) $id) ]) as $post_id) {
                if (! array_key_exists($post_id, $answers)) {
                    $answers[ $post_id ] = Stage_First::post_refusal($post_id);
                }
                if (null !== $answers[ $post_id ] && ( 'object_id' !== $column || ! self::names_no_post($row['term_taxonomy_id'] ?? 0) )) {
                    return $answers[ $post_id ];
                }
            }
        }
        return null;
    }

    /**
     * Whether a taxonomy is only for things that are not posts, so an
     * object_id under it that equals a post's id is not that post: a link
     * category on a link. One that is not registered, or that names a type
     * this class does not know, cannot be told apart and counts as a
     * post's, so a row under it is refused when the ids match.
     */
    public static function is_not_for_posts(string $taxonomy): bool
    {
        $registered = get_taxonomy($taxonomy);
        $types      = false === $registered ? [] : $registered->object_type;
        return [] !== $types && [] === array_diff($types, self::NOT_POSTS);
    }

    private static function names_no_post(mixed $term_taxonomy_id): bool
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb || ! is_numeric($term_taxonomy_id)) {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a guard read; core has no lookup of a taxonomy by term_taxonomy_id alone that does not need the taxonomy registered.
        $taxonomy = $wpdb->get_var($wpdb->prepare('SELECT taxonomy FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, (int) $term_taxonomy_id));
        return is_string($taxonomy) && self::is_not_for_posts($taxonomy);
    }

    /** The column that names the post, or null for a table this does not cover and while the switch is off. */
    private static function column(string $table): ?string
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb || ! Stage_First::covers_posts()) {
            return null;
        }
        $columns = [ $wpdb->posts => 'id', $wpdb->postmeta => 'post_id', $wpdb->term_relationships => 'object_id' ];
        return array_change_key_case($columns, CASE_LOWER)[ strtolower($table) ] ?? null;
    }

    /**
     * Every row an equality WHERE matches, only the columns that say what it
     * belongs to, matched as wpdb::update() and wpdb::delete() match them.
     *
     * @param array<array-key, mixed> $where
     * @return list<array<array-key, mixed>>
     */
    private static function matching(string $table, array $where): array
    {
        $wpdb   = $GLOBALS['wpdb'] ?? null;
        $column = self::column($table);
        if (! $wpdb instanceof \wpdb || null === $column) {
            return [];
        }
        $values     = 'object_id' === $column ? [ $column, 'term_taxonomy_id', $table ] : [ $column, $table ];
        $select     = 'object_id' === $column ? '%i, %i' : '%i';
        $conditions = [];
        foreach ($where as $name => $value) {
            $values[] = (string) $name;
            if (null === $value) {
                $conditions[] = '%i IS NULL';
                continue;
            }
            $conditions[] = '%i = ' . ( '%d' === ( $wpdb->field_types[ $name ] ?? '' ) ? '%d' : '%s' );
            $values[]     = $value;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a guard read of the live rows the imminent write will touch; the format is assembled only from the literal fragments above and every identifier and value is bound through $values.
        $rows = $wpdb->get_results($wpdb->prepare('SELECT DISTINCT ' . $select . ' FROM %i WHERE ' . implode(' AND ', $conditions), $values), ARRAY_A);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
