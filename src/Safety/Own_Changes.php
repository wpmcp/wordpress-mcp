<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Changes a tool call makes to a created post along the way, with no undo
 * point of the post's own (wordpress-mcp#1917): deleting a category takes it
 * off the post, deleting an image clears it as the featured image. That is
 * not a person's edit, so what the creation left (Creation_Targets) is read
 * again after the call, provided that the post was as WPMCP had left it
 * before the change, and that the call belongs to the creating session or is
 * an undo. A person's earlier edit, and another session's work, still block.
 */
final class Own_Changes
{
    private const UNDO_TOOLS = [ 'wpmcp/rollback-operation', 'wpmcp/rollback-session' ];

    /** Hook => the position of the post id in its arguments. */
    private const HOOKS = [
        'pre_post_update'           => 0,
        'add_post_meta'             => 0,
        'update_post_meta'          => 1,
        'delete_post_meta'          => 1,
        'add_term_relationship'     => 0,
        'delete_term_relationships' => 0,
    ];

    /** @var array<int, string>|null Post id => operation id of its live creation; null until a call changes a post. */
    private static ?array $created = null;

    /** @var array<int, bool> Posts this call touched => whether each was as WPMCP had left it before. */
    private static array $touched = [];

    /** The outermost tool call starts (Registrar). */
    public static function begin(): void
    {
        self::$created = null;
        self::$touched = [];
        foreach (array_keys(self::HOOKS) as $hook) {
            add_action($hook, [ self::class, 'on_change' ], 1, 3);
        }
        add_action('before_delete_post', [ self::class, 'on_delete' ], 1);
        add_action('delete_attachment', [ self::class, 'on_delete' ], 1);
    }

    /** The outermost tool call ends (Registrar), after Creation_Targets::settle(). $mark is the call's Operation_Context mark. */
    public static function settle(string $tool, int $mark): void
    {
        foreach (array_keys(self::HOOKS) as $hook) {
            remove_action($hook, [ self::class, 'on_change' ], 1);
        }
        remove_action('before_delete_post', [ self::class, 'on_delete' ], 1);
        remove_action('delete_attachment', [ self::class, 'on_delete' ], 1);

        $as_left       = array_keys(array_filter(self::$touched));
        $created       = self::$created ?? [];
        self::$touched = [];
        self::$created = null;
        if ([] === $as_left) {
            return;
        }
        $sessions = array_map(static fn (string $op): ?string => Operation_Context::session_of($op), Operation_Context::between($mark));
        foreach ($as_left as $post_id) {
            $row = Snapshot_Store::get_by_operation($created[ $post_id ] ?? '');
            if (null !== $row && (in_array($tool, self::UNDO_TOOLS, true) || in_array($row['session_id'] ?? null, $sessions, true))) {
                Creation_Targets::read_again($row, $post_id);
            }
        }
    }

    /** A post is about to change. */
    public static function on_change(mixed ...$args): void
    {
        $id = $args[ self::HOOKS[ (string) current_filter() ] ?? 0 ] ?? 0;
        if (is_numeric($id)) {
            self::touch((int) $id);
        }
    }

    /** A post is about to be deleted: core changes the posts that point at it. */
    public static function on_delete(mixed $deleted): void
    {
        $deleted = is_numeric($deleted) ? (int) $deleted : 0;
        foreach (array_keys(self::created()) as $post_id) {
            $points_at = [ wp_get_post_parent_id($post_id), get_post_thumbnail_id($post_id) ];
            if ($deleted > 0 && in_array($deleted, $points_at, true)) {
                self::touch($post_id);
            }
        }
    }

    /**
     * Snapshot_Store::save(): a tool is about to write rows directly, which
     * no hook reports.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function on_rows(array $snapshot): void
    {
        $data  = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $wpdb  = $GLOBALS['wpdb'] ?? null;
        $table = $data['table'] ?? null;
        if ('db_rows' !== ($snapshot['object_type'] ?? null) || ! $wpdb instanceof \wpdb || ! in_array($table, [ $wpdb->posts, $wpdb->postmeta ], true)) {
            return;
        }
        foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $row) {
            $id = is_array($row) ? $row['ID'] ?? $row['post_id'] ?? 0 : 0;
            if (is_numeric($id)) {
                self::touch((int) $id);
            }
        }
    }

    private static function touch(int $post_id): void
    {
        if (isset(self::$touched[ $post_id ]) || ! isset(self::created()[ $post_id ])) {
            return;
        }
        $row = Snapshot_Store::get_by_operation(self::created()[ $post_id ]);
        // Set first: reading the post must not come back here.
        self::$touched[ $post_id ] = false;
        self::$touched[ $post_id ] = null !== $row && true === Rollback_Conflicts::as_created($row, 'post', $post_id);
    }

    /** @return array<int, string> */
    private static function created(): array
    {
        return self::$created ??= Snapshot_Store::live_creations(Creation_Targets::POSTS);
    }
}
