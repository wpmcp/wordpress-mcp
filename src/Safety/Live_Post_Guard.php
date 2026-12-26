<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Tools\Content\Stage_First;
use WPMCP\Tools\CustomCode\Custom_Code_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps tools from changing a published post or page while the site edits
 * those through a stage (wordpress-mcp#1907, Stage_First::covers_posts()).
 *
 * Two checks, both off with the switch:
 *
 *  1. Safe_Mutation asks before it takes a snapshot, so a write that has an
 *     undo point is refused with nothing captured and nothing written.
 *  2. While a tool call runs (Registrar), WordPress's own filters in front of
 *     a post, meta or term write are watched, for the ways that have no undo
 *     point: the REST API, another plugin's ability, an integration.
 *
 * Not an edit, so left alone: undo, publishing a stage, a post the same call
 * created or published, caches and editor bookkeeping
 * (Conflict_State::is_volatile()), and what deleting a term or an image does
 * to the posts that used it. Writes outside a tool call (a person's save,
 * cron) are watched only when they go through Safe_Mutation.
 */
final class Live_Post_Guard
{
    private const UNDO_TOOLS = [ 'wpmcp/rollback-operation', 'wpmcp/rollback-session' ];

    /** Filter or action => [method, accepted arguments]. */
    private const HOOKS = [
        'wp_insert_post_empty_content'        => [ 'on_save', 2 ],
        'pre_trash_post'                      => [ 'on_post', 2 ],
        'pre_untrash_post'                    => [ 'on_post', 2 ],
        'pre_delete_post'                     => [ 'on_post', 2 ],
        'add_post_metadata'                   => [ 'on_meta', 3 ],
        'update_post_metadata'                => [ 'on_meta', 3 ],
        'delete_post_metadata'                => [ 'on_meta', 3 ],
        'update_post_metadata_by_mid'         => [ 'on_meta_row', 2 ],
        'delete_post_metadata_by_mid'         => [ 'on_meta_row', 2 ],
        'add_term_relationship'               => [ 'on_terms', 1 ],
        'delete_term_relationships'           => [ 'on_terms', 1 ],
        'pre_delete_term'                     => [ 'on_term_deletion', 0 ],
        'delete_term'                         => [ 'on_term_deleted', 0 ],
    ];

    /**
     * The tool calls under way, the innermost last: the highest post id when
     * it started, so a later one is its own creation (0 for an undo, which
     * may write any post), the posts it may write, and how many terms it is
     * deleting.
     *
     * @var array<int, array{newest: int, cleared: array<int, true>, deleting: int}|null> null: this call is not watched
     */
    private static array $calls = [];

    /** The original a stage is being published onto, or 0. */
    private static int $publishing = 0;

    /** A tool call starts (Registrar). Every enter() is followed by one leave(). */
    public static function enter(string $tool, bool $read_only): void
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if ($read_only || ! $wpdb instanceof \wpdb || ! Stage_First::covers_posts()) {
            self::$calls[] = null;
            return;
        }
        if ([] === array_filter(self::$calls)) {
            foreach (self::HOOKS as $hook => [ $method, $accepted ]) {
                add_filter($hook, [ self::class, $method ], PHP_INT_MIN, $accepted);
            }
        }
        $newest = 0;
        if (! in_array($tool, self::UNDO_TOOLS, true)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the newest id right now, read from the primary key.
            $newest = (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}");
        }
        self::$calls[] = [ 'newest' => $newest, 'cleared' => [], 'deleting' => 0 ];
    }

    /** The tool call that started last ends (Registrar). */
    public static function leave(): void
    {
        $call = array_pop(self::$calls);
        if (null === $call || [] !== array_filter(self::$calls)) {
            return;
        }
        foreach (self::HOOKS as $hook => [ $method ]) {
            remove_filter($hook, [ self::class, $method ], PHP_INT_MIN);
        }
    }

    /**
     * Run the publish of a stage, which is how a change reaches $original.
     *
     * @template T
     * @param callable(): T $publish
     * @return T
     */
    public static function publishing(int $original, callable $publish): mixed
    {
        $outer            = self::$publishing;
        self::$publishing = $original;
        try {
            return $publish();
        } finally {
            self::$publishing = $outer;
        }
    }

    /**
     * Safe_Mutation is about to write this object.
     *
     * @throws Post_Write_Refused
     */
    public static function assert_target(mixed $type, mixed $id): void
    {
        $post_id = 0;
        if ('post' === $type && is_numeric($id)) {
            $post_id = (int) $id;
        } elseif ('option' === $type && is_string($id) && class_exists(Custom_Code_Store::class) && 1 === preg_match('/(\d+)\z/', $id, $m) && Custom_Code_Store::post_option((int) $m[1]) === $id) {
            // The CSS of one page is an option of its own.
            $post_id = (int) $m[1];
        } elseif ('aioseo_row' === $type && is_string($id) && str_starts_with($id, 'post:')) {
            // All in One SEO keeps these in its own table, which a stage does not carry.
            self::assert_writable((int) substr($id, 5), 'All in One SEO keeps these fields in its own table and a staged copy does not carry them, so ask a person to change them in wp-admin.');
            return;
        }
        self::assert_writable($post_id);
    }

    /**
     * The refusal for writing these rows of a table directly, or null.
     *
     * @param array<array-key, mixed> $rows
     */
    public static function rows_refusal(mixed $table, array $rows): ?\WP_Error
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (! $wpdb instanceof \wpdb || ! in_array($table, [ $wpdb->posts, $wpdb->postmeta ], true) || ! Stage_First::covers_posts()) {
            return null;
        }
        $column = $table === $wpdb->posts ? 'ID' : 'post_id';
        foreach ($rows as $row) {
            $id      = is_array($row) ? $row[ $column ] ?? 0 : 0;
            $refusal = is_numeric($id) ? self::refusal((int) $id) : null;
            if (null !== $refusal) {
                return $refusal;
            }
        }
        return null;
    }

    /**
     * Safe_Mutation captured the rows a direct table write is about to change.
     *
     * @param array<array-key, mixed> $snapshot
     * @throws Post_Write_Refused
     */
    public static function assert_rows(array $snapshot): void
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        if ('db_rows' === ($snapshot['object_type'] ?? null)) {
            self::stop(self::rows_refusal($data['table'] ?? null, is_array($data['rows'] ?? null) ? $data['rows'] : []));
        }
    }

    /** wp_insert_post(), which wp_update_post() calls too, before anything is written. */
    public static function on_save(mixed $empty, mixed $post): mixed
    {
        $id = is_array($post) ? $post['ID'] ?? 0 : 0;
        self::assert_watched_write(is_numeric($id) ? (int) $id : 0);
        return $empty;
    }

    public static function on_post(mixed $done, mixed $post): mixed
    {
        self::assert_watched_write($post instanceof \WP_Post ? $post->ID : 0);
        return $done;
    }

    public static function on_meta(mixed $done, mixed $post_id, mixed $key): mixed
    {
        // Without a post id core takes one value off every post that has it, as when an image is deleted.
        if (is_numeric($post_id) && is_string($key) && ! Conflict_State::is_volatile($key)) {
            self::assert_watched_write((int) $post_id);
        }
        return $done;
    }

    public static function on_meta_row(mixed $done, mixed $meta_id): mixed
    {
        $row = is_numeric($meta_id) ? get_metadata_by_mid('post', (int) $meta_id) : false;
        return is_object($row) ? self::on_meta($done, $row->post_id ?? 0, $row->meta_key ?? '') : $done;
    }

    public static function on_terms(mixed $post_id): mixed
    {
        $call = end(self::$calls);
        if (is_numeric($post_id) && is_array($call) && 0 === $call['deleting']) {
            self::assert_writable((int) $post_id);
        }
        return $post_id;
    }

    public static function on_term_deletion(mixed $term = null): mixed
    {
        self::count_deletion(1);
        return $term;
    }

    public static function on_term_deleted(mixed $term = null): mixed
    {
        self::count_deletion(-1);
        return $term;
    }

    private static function count_deletion(int $by): void
    {
        $last = array_key_last(self::$calls);
        if (null !== $last && null !== self::$calls[ $last ]) {
            self::$calls[ $last ]['deleting'] += $by;
        }
    }

    /**
     * A write seen on a WordPress filter: a read-only tool called from a
     * watched one (a cache it fills) is not watched itself.
     *
     * @throws Post_Write_Refused
     */
    private static function assert_watched_write(int $post_id): void
    {
        if (null !== ( self::$calls[ count(self::$calls) - 1 ] ?? null )) {
            self::assert_writable($post_id);
        }
    }

    /** @throws Post_Write_Refused */
    private static function assert_writable(int $post_id, string $instead = ''): void
    {
        if ($post_id <= 0) {
            return;
        }
        $call = end(self::$calls);
        if (is_array($call) && ( isset($call['cleared'][ $post_id ]) || $post_id > $call['newest'] )) {
            return;
        }
        self::stop(self::refusal($post_id, $instead));
        // Allowed now, so allowed for the rest of this call: publishing a draft
        // writes the row first and its meta and terms when it is already live.
        foreach (self::$calls as $i => $open) {
            if (null !== $open) {
                $open['cleared'][ $post_id ] = true;
                self::$calls[ $i ]           = $open;
            }
        }
    }

    private static function refusal(int $post_id, string $instead = ''): ?\WP_Error
    {
        return $post_id === self::$publishing ? null : Stage_First::post_refusal($post_id, $instead);
    }

    private static function stop(?\WP_Error $refusal): void
    {
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }
    }
}
