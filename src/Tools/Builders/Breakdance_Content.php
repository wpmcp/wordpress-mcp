<?php

namespace WPMCP\Tools\Builders;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Post_Write_Refused;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read/write access to a page's layout on the Breakdance engine, which
 * lives in the `_breakdance_data` postmeta for Breakdance (`breakdance_data`
 * on pages saved by Breakdance 1.x, see Breakdance_Cache::prefix()) and in
 * `_oxygen_data` for Oxygen 6 (the same engine under another meta prefix):
 * a JSON object whose `tree_json_string` key holds the document as a JSON
 * string (see Breakdance_Tree for its shape). The engine writes that row
 * with wp_slash(wp_json_encode(...)) and reads it back with json_decode();
 * wpmcp does exactly the same, so the row it stores is the row the builder
 * would store. The generated CSS cache rows (see Breakdance_Cache) sit
 * beside it. All of it is ordinary postmeta, so the post snapshot in
 * Safe_Mutation::run() captures and restores every row exactly.
 *
 * `post_content` is not the engine's storage (a page keeps whatever it held
 * before the builder took over), so it is left alone.
 *
 * Every method takes the builder slug, 'breakdance' or 'oxygen'.
 * @api pro
 */
class Breakdance_Content
{
    /** @api pro */
    public const DATA_META_KEY = '_breakdance_data';

    /**
     * The data row a builder's page uses: the one it has, else the one the loaded builder writes.
     *
     * @api pro
     */
    public static function data_key(string $builder = 'breakdance', int $post_id = 0): string
    {
        return Breakdance_Cache::data_key($builder, $post_id);
    }

    /**
     * The stored document, or null when absent or not a valid tree.
     *
     * @api pro
     */
    public static function get_document(int $post_id, string $builder = 'breakdance'): ?object
    {
        $raw   = get_post_meta($post_id, self::data_key($builder, $post_id), true);
        $outer = is_string($raw) ? json_decode($raw, true) : null;
        $tree  = is_array($outer) ? ($outer['tree_json_string'] ?? null) : null;

        return is_string($tree) ? Breakdance_Tree::decode($tree) : null;
    }

    /**
     * @return array<string,mixed>
     *
     * @api pro
     */
    public static function read(int $post_id, string $builder = 'breakdance'): array
    {
        $doc = self::get_document($post_id, $builder) ?? Breakdance_Tree::blank();

        $out = [
            'post_id'       => $post_id,
            'builder'       => $builder,
            'plugin_active' => Breakdance_Cache::plugin_active($builder),
            'next_node_id'  => $doc->_nextNodeId ?? null,
            'tree'          => Breakdance_Tree::nodes($doc),
        ];

        // Writes on both products are pinned to the hash of the stored row
        // (issues #634, #635), and the read names the loaded version and the
        // revisions restore can put back.
        $version = Breakdance_Page::plugin_version($builder);
        $out    += [
            'plugin_version' => $version,
            'hash'           => Breakdance_Page::hash($post_id, $builder),
            'revisions'      => Breakdance_Page::revisions($post_id, $builder),
        ];
        $note = Breakdance_Page::version_note($builder, $version);
        if (null !== $note) {
            $out['version_note'] = $note;
        }

        return $out;
    }

    /**
     * The refusal for a document holding a new value wp_kses_post would
     * change, or new code (see Breakdance_Code_Fields), or null. Post meta
     * skips kses, so a user without
     * unfiltered_html could otherwise store a script on the page. Values the
     * stored document holds, or $known holds (the stored source a copy, an
     * insert or a restore takes them from), were stored by someone allowed to.
     *
     * @param mixed $known Decoded data whose strings count as already stored.
     * @api pro
     */
    public static function kses_refusal(int $post_id, object $doc, string $builder = 'breakdance', mixed $known = null): ?\WP_Error
    {
        $subject = 'oxygen' === $builder ? 'Oxygen page' : 'Breakdance page';

        return (new Kses_Safety())->values_refusal([self::get_document($post_id, $builder), $known], $doc, $subject, new Breakdance_Code_Fields($builder));
    }

    /**
     * Store a document and refresh the generated cache: the stale cache rows
     * are dropped (the builder rebuilds missing rows on the next page view)
     * and, when the plugin is loaded, rebuilt right away. A write that
     * changes nothing touches nothing.
     *
     * @param mixed $known See kses_refusal().
     * @throws Post_Write_Refused When a new value would not survive kses; nothing is written.
     * @api pro
     */
    public static function save(int $post_id, object $doc, string $builder = 'breakdance', mixed $known = null): void
    {
        $refusal = self::kses_refusal($post_id, $doc, $builder, $known);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused($refusal);
        }

        $key   = self::data_key($builder, $post_id);
        $value = (string) wp_json_encode(['tree_json_string' => Breakdance_Tree::encode($doc)]);

        if (get_post_meta($post_id, $key, true) === $value) {
            return;
        }

        update_post_meta($post_id, $key, wp_slash($value));
        foreach (Breakdance_Cache::cache_keys($builder, $post_id) as $cache_key) {
            delete_post_meta($post_id, $cache_key);
        }
        Breakdance_Cache::regenerate($post_id, $builder);
    }
}
