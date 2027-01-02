<?php

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the undo reads and writes the Code Snippets row image live; a cached read would restore a stale image.

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Snapshot of one Code Snippets snippet (the 'code_snippet' type), taken
 * before every Code_Snippets_Pack write.
 *
 * Code Snippets 4.1 keeps a site's snippets in one table (its
 * code_snippets()->db->get_table_name(false), {prefix}snippets) and the
 * time each one was last switched off in the recently_active_snippets
 * option. The snapshot is the snippet's whole row, every column verbatim
 * (NULLs included), plus its entry in that option, so the undo puts back
 * exactly what was there: the code, name, description, tags, scope,
 * priority, modified time, revision and authorship columns. Since 4.2 it
 * also keeps three per-snippet switches in options of their own
 * (SETTING_OPTIONS), captured and restored the same way. Once the row is
 * back, Code Snippets' own update or trash action runs, so the files it
 * generates for file-based execution follow the undo. The table is
 * always rebuilt from Code Snippets' own helper (or the site prefix), never
 * read from the snapshot, so a snapshot can never name another table.
 *
 * A snapshot taken before a create holds no row (existed:false) and is
 * re-keyed to the new id once Code Snippets assigned it (created()); its
 * undo deletes that snippet through Code Snippets' own delete_snippet(), so
 * its flat file and caches go with it, provided the row is still the one
 * the create wrote (its modified time matches).
 *
 * THE ACTIVE FLAG IS NEVER RESTORED AS ACTIVE, as with the plugin's own
 * stored snippets (Rollback_Service::apply_php_snippet_snapshot()): an undo
 * does not pass the PHP execution gate, so restoring active=1 would make
 * rollback a second, ungated door to running code. A snippet that is
 * active when the undo runs is first switched off through Code Snippets'
 * own deactivate_snippet() (its hooks and flat files follow), then the row
 * image goes back with active=0; a trashed row (active=-1) stays trashed.
 * So undoing an activation deactivates, and undoing a deactivation leaves
 * the snippet off; activation always goes back through the gated op.
 */
final class Code_Snippet_Snapshot
{
    public const TYPE = 'code_snippet';

    /** Code Snippets' option of snippet id => time it was last switched off. */
    public const RECENTLY_ACTIVE = 'recently_active_snippets';

    /** Code Snippets' options of snippet id => per-snippet switch (Code Snippets 4.2). */
    private const SETTING_OPTIONS = [ 'code_snippets_public_source', 'code_snippets_run_php', 'code_snippets_process_shortcodes' ];

    /** The site's snippets table, from Code Snippets' own helper when it is loaded. */
    public static function table(): string
    {
        global $wpdb;
        if (function_exists('Code_Snippets\code_snippets')) {
            $plugin = \Code_Snippets\code_snippets();
            if (isset($plugin->db) && is_object($plugin->db) && method_exists($plugin->db, 'get_table_name')) {
                $table = (string) $plugin->db->get_table_name(false);
                if (1 === preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    return $table;
                }
            }
        }
        return $wpdb->prefix . 'snippets';
    }

    /** One snippet row as stored, or null. */
    public static function row(int $id): ?array
    {
        global $wpdb;
        if ($id <= 0) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function capture(int $id): array
    {
        $row = self::row($id);
        return [
            'object_type' => self::TYPE,
            'object_id'   => $id,
            'data'        => [
                'id'              => $id,
                'existed'         => null !== $row,
                'row'             => $row,
                'recently_active' => self::entry(self::RECENTLY_ACTIVE, $id),
                'settings'        => self::settings($id),
            ],
        ];
    }

    /** The snapshot of a snippet a create just wrote, keyed by its new id. */
    public static function created(int $id): array
    {
        $row = self::row($id);
        return [
            'object_type' => self::TYPE,
            'object_id'   => $id,
            'data'        => [
                'id'       => $id,
                'existed'  => false,
                'row'      => null,
                'modified' => (string) ($row['modified'] ?? ''),
            ],
        ];
    }

    /** Undo one Code Snippets write. Returns a warning, or null. */
    public static function restore(array $snapshot): ?string
    {
        global $wpdb;

        $data = (array) ($snapshot['data'] ?? []);
        $id   = (int) ($snapshot['object_id'] ?? 0);
        if ($id <= 0) {
            return null; // A create that never wrote a row: nothing to undo.
        }
        $table   = self::table();
        $current = self::row($id);

        if (empty($data['existed'])) {
            if (null === $current) {
                return null; // Already gone.
            }
            if ((string) ($data['modified'] ?? '') !== (string) ($current['modified'] ?? '')) {
                return "Code snippet {$id} was changed after this operation created it; it was left in place.";
            }
            self::switch_off($id, $current);
            $deleted = function_exists('Code_Snippets\delete_snippet') && \Code_Snippets\delete_snippet($id, false);
            if (! $deleted) {
                $wpdb->delete($table, [ 'id' => $id ], [ '%d' ]);
            }
            self::put_entry(self::RECENTLY_ACTIVE, $id, null);
            self::flush($table);
            return null === self::row($id) ? null : "Code snippet {$id} created by this operation could not be deleted; it was left in place.";
        }

        $image = $data['row'] ?? null;
        if (! is_array($image) || (int) ($image['id'] ?? 0) !== $id) {
            return "The snapshot of code snippet {$id} is malformed; nothing was restored.";
        }
        self::switch_off($id, $current);
        if (1 === (int) ($image['active'] ?? 0)) {
            $image['active'] = 0;
        }
        if (false === $wpdb->replace($table, $image)) {
            self::flush($table);
            return "Code snippet {$id} could not be restored" . ($wpdb->last_error ? ' (' . $wpdb->last_error . ')' : '') . '.';
        }
        self::put_entry(self::RECENTLY_ACTIVE, $id, $data['recently_active'] ?? null);
        // Undo points taken before this key existed leave the switches alone.
        foreach ((array) ($data['settings'] ?? []) as $option => $value) {
            if (in_array($option, self::SETTING_OPTIONS, true)) {
                self::put_entry($option, $id, $value);
            }
        }
        self::flush($table);
        return self::announce($id, $table);
    }

    /** Tell Code Snippets the row changed, so the files it generates follow. Returns a warning, or null. */
    private static function announce(int $id, string $table): ?string
    {
        if (! function_exists('Code_Snippets\get_snippet')) {
            return null;
        }
        try {
            $row     = self::row($id);
            $snippet = \Code_Snippets\get_snippet($id, false);
            if (null === $row || ! is_object($snippet)) {
                return null;
            }
            // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Code Snippets' own actions, run as its save and trash functions run them.
            if ('-1' !== $row['active']) {
                do_action('code_snippets/update_snippet', $snippet, $table, $snippet, $snippet);
            } else {
                do_action('code_snippets/trash_snippet', $snippet, false);
            }
            // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores
        } catch (\Throwable $e) {
            return "Code snippet {$id} was restored, but Code Snippets could not refresh its files: " . $e->getMessage();
        } finally {
            self::flush($table);
        }
        return null;
    }

    /** Switch a currently active snippet off through Code Snippets, so its hooks and flat files follow. */
    private static function switch_off(int $id, ?array $current): void
    {
        global $wpdb;
        if (null === $current || 1 !== (int) ($current['active'] ?? 0)) {
            return;
        }
        if (function_exists('Code_Snippets\deactivate_snippet')) {
            \Code_Snippets\deactivate_snippet($id, false);
        }
        if (1 === (int) (self::row($id)['active'] ?? 0)) {
            $wpdb->update(self::table(), [ 'active' => 0 ], [ 'id' => $id ], [ '%d' ], [ '%d' ]);
        }
    }

    /** @return array<string, mixed> This snippet's entry in each of SETTING_OPTIONS. */
    private static function settings(int $id): array
    {
        $out = [];
        foreach (self::SETTING_OPTIONS as $option) {
            $out[ $option ] = self::entry($option, $id);
        }
        return $out;
    }

    /** This snippet's entry in one of Code Snippets' id-keyed options, or null. */
    private static function entry(string $option, int $id): mixed
    {
        $all = get_option($option, []);
        return is_array($all) && array_key_exists($id, $all) ? $all[ $id ] : null;
    }

    /** Put this snippet's entry in one of those options back as captured. */
    private static function put_entry(string $option, int $id, mixed $value): void
    {
        $all = get_option($option, []);
        $all = is_array($all) ? $all : [];
        if (null === $value) {
            if (! array_key_exists($id, $all)) {
                return;
            }
            unset($all[ $id ]);
        } else {
            if (array_key_exists($id, $all) && $all[ $id ] === $value) {
                return;
            }
            $all[ $id ] = $value;
        }
        update_option($option, $all);
    }

    /** Drop Code Snippets' cached snippet lists, as its own writes do. */
    private static function flush(string $table): void
    {
        if (function_exists('Code_Snippets\clean_snippets_cache')) {
            \Code_Snippets\clean_snippets_cache($table);
        }
    }
}
