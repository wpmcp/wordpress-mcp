<?php

declare(strict_types=1);

namespace WPMCP\Tools\Builders;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Divi global modules inside a page (wpmcp-pro#1146).
 *
 * A global module is one Divi Library post (`et_pb_layout`) shared by every
 * page that uses it. A Divi 5 page names it with a `divi/global-layout` block
 * (`globalModule` is the post, `localAttrs` a snapshot of its settings); a
 * Divi 4 page holds the module's own shortcode with `global_module="4"`.
 * Divi renders the library post either way and takes from the page only what
 * the library leaves unsynced, so an edit of a synced value is stored and
 * never seen.
 *
 * Such an edit is refused, naming the library post to edit. What Divi would
 * show passes: values the library unsyncs (Divi 5 `localAttrsMap`, for the
 * paths the page lists in `localAttrOverridePaths`; Divi 4
 * `_et_pb_excluded_global_options`), a Divi 4 module's settings, and adding,
 * moving, removing or detaching a module. The rules were checked against the
 * pages Divi 5.18 renders; where they leave doubt, the edit passes.
 * @api pro
 */
final class Divi_Globals
{
    private const REFERENCE = 'divi/global-layout';

    private const LAYOUT_TYPES = ['et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout'];

    /** The settings a Divi 4 library item leaves to the page, as a JSON list. */
    private const UNSYNCED_META = '_et_pb_excluded_global_options';

    /** Settings of the reference itself, not of the module it shows. */
    private const REFERENCE_KEYS = [
        'globalModule', 'globalParent', 'globalModuleTemplate', 'blockName', 'builderVersion', 'syncNodeId',
        'localAttrs', 'localAttrOverridePaths', 'localAttrsMap', 'localChildren', 'localModule',
    ];

    /** Snapshot keys Divi reads from the page whatever the library says. */
    private const LOCAL_KEYS = ['localModule', 'localModulePreset', 'localGroupPreset'];

    /**
     * Why new page content must not be stored, or null.
     *
     * @api pro
     */
    public static function refusal(string $before, string $after): ?\WP_Error
    {
        if (Divi5_Blocks::is_divi5($after)) {
            return self::blocks_refusal($before, $after);
        }

        return self::shortcodes_refusal($before, $after);
    }

    /**
     * A Divi 5 tree with every global module marked with its library post.
     *
     * @param array<mixed> $tree
     * @return array<mixed>
     * @api pro
     */
    public static function mark(array $tree): array
    {
        foreach ($tree as &$node) {
            if (! is_array($node)) {
                continue;
            }
            $shared = self::REFERENCE === ($node['name'] ?? '') ? self::library_post(self::attrs($node)['globalModule'] ?? null) : null;
            if (null !== $shared) {
                $node['global'] = self::note($shared);
            }
            $node['children'] = self::mark(self::part($node, 'children'));
        }

        return $tree;
    }

    /**
     * The global modules in a Divi 4 page, which is read as one string.
     *
     * @return list<array<string,mixed>>
     * @api pro
     */
    public static function listed(string $content): array
    {
        $out = [];
        foreach (self::shortcodes($content) as [ $shared, $node ]) {
            $out[] = ['path' => $node['path'] ?? '', 'tag' => $node['tag'] ?? ''] + self::note($shared);
        }

        return $out;
    }

    // --------------------------------------------------------------- Divi 5

    private static function blocks_refusal(string $before, string $after): ?\WP_Error
    {
        $old = self::references($before);
        foreach (self::references($after) as $id => $edited) {
            $shared = self::library_post($id);
            if (null === $shared || ! isset($old[ $id ])) {
                continue;
            }
            $module = self::library_block($shared->post_content);
            foreach ($edited as $reference) {
                // Each is judged against the nearest copy the page held, so a
                // moved or untouched reference always passes.
                $unseen = null;
                foreach ($old[ $id ] as $held) {
                    $found = self::unseen_block_edit($held, $reference, $module, $shared->post_content);
                    if (null === $unseen || count($found) < count($unseen)) {
                        $unseen = $found;
                    }
                }
                if (null !== $unseen && [] !== $unseen) {
                    return self::error($shared, $unseen, 'To change only this page, replace the divi/global-layout block with the module itself.');
                }
            }
        }

        return null;
    }

    /**
     * The changed settings Divi would not show.
     *
     * @param array<mixed> $held
     * @param array<mixed> $edited
     * @param array<mixed> $module The library's own block.
     * @return list<string>
     */
    private static function unseen_block_edit(array $held, array $edited, array $module, string $library): array
    {
        $was   = self::attrs($held);
        $now   = self::attrs($edited);
        $local = self::part($now, 'localAttrs');
        if (true === ($local['localModule'] ?? false)) {
            return [];
        }

        $out = [];
        foreach (self::changed_keys($was, $now) as $key) {
            if (! in_array($key, self::REFERENCE_KEYS, true)) {
                $out[] = $key;
            }
        }

        $map   = self::part(self::attrs($module), 'localAttrsMap');
        $owned = array_key_exists('localAttrOverridePaths', $now) ? self::part($now, 'localAttrOverridePaths') : null;
        foreach (self::changed_keys(self::leaves(self::part($was, 'localAttrs')), self::leaves($local)) as $path) {
            if (in_array(explode('.', $path)[0], self::LOCAL_KEYS, true)) {
                continue;
            }
            if (! self::unsynced($path, $map) || (null !== $owned && ! self::covered($path, $owned))) {
                $out[] = 'localAttrs.' . $path;
            }
        }

        // The library's own children show unless it unsyncs them, or one of
        // them has unsynced values or a slot of its own.
        $nested = (string) wp_json_encode(self::part($module, 'children'));
        if (
            self::plain(self::part($held, 'children')) !== self::plain(self::part($edited, 'children'))
            && true !== (self::attrs($module)['localChildren'] ?? false)
            && ! str_contains($nested, 'localAttrsMap')
            && ! str_contains($library, 'wp:divi/global-slot')
        ) {
            $out[] = 'children';
        }

        return $out;
    }

    /**
     * Whether the library leaves a settings path to the page: a map entry
     * names a setting, and optionally one field of it, stored directly or
     * under a breakpoint and a state.
     *
     * @param array<mixed> $map
     */
    private static function unsynced(string $path, array $map): bool
    {
        $parts = explode('.', $path);
        foreach ($map as $entry) {
            $name = is_array($entry) ? self::text($entry['attrName'] ?? '') : '';
            if ('' === $name) {
                continue;
            }
            $attr = explode('.', $name);
            $sub  = self::text($entry['subName'] ?? '');
            if (array_slice($parts, 0, count($attr)) !== $attr) {
                continue;
            }
            $field = '' === $sub ? [] : explode('.', $sub);
            if (
                array_slice($parts, count($attr), count($field)) === $field
                || array_slice($parts, count($attr) + 2, count($field)) === $field
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<mixed> $owned */
    private static function covered(string $path, array $owned): bool
    {
        foreach ($owned as $prefix) {
            $prefix = self::text($prefix);
            if ('' !== $prefix && str_starts_with($path . '.', $prefix . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every reference in a Divi 5 layout, by library post id.
     *
     * @return array<int,list<array<mixed>>>
     */
    private static function references(string $content): array
    {
        if (! str_contains($content, self::REFERENCE)) {
            return [];
        }
        $found = [];
        $visit = static function (array $nodes) use (&$visit, &$found): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (self::REFERENCE === ($node['name'] ?? '')) {
                    $found[ (int) self::text(self::attrs($node)['globalModule'] ?? '') ][] = $node;
                    // What it holds is judged as part of it.
                    continue;
                }
                $visit(self::part($node, 'children'));
            }
        };
        $visit(self::block_tree($content));

        return $found;
    }

    /** @return array<mixed> */
    private static function library_block(string $content): array
    {
        $first = self::block_tree($content)[0] ?? null;

        return is_array($first) ? $first : [];
    }

    /** @return array<mixed> */
    private static function block_tree(string $content): array
    {
        try {
            return Divi5_Blocks::tree($content);
        } catch (\InvalidArgumentException $e) {
            return [];
        }
    }

    // --------------------------------------------------------------- Divi 4

    private static function shortcodes_refusal(string $before, string $after): ?\WP_Error
    {
        $old = self::shortcodes($before);
        foreach (self::shortcodes($after) as [ $shared, $edited ]) {
            $unseen = null;
            foreach ($old as [ $was, $held ]) {
                if ($was->ID !== $shared->ID || $held['tag'] !== $edited['tag']) {
                    continue;
                }
                $found = self::unseen_shortcode_edit($held, $edited, $shared);
                if (null === $unseen || count($found) < count($unseen)) {
                    $unseen = $found;
                }
            }
            if (null !== $unseen && [] !== $unseen) {
                return self::error($shared, $unseen, 'To change only this page, remove the global_module attribute from the module.');
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $held
     * @param array<mixed> $edited
     * @return list<string>
     */
    private static function unseen_shortcode_edit(array $held, array $edited, \WP_Post $shared): array
    {
        $tag    = self::text($edited['tag'] ?? '');
        $module = self::first_tag(WPBakery_Shortcodes::tree($shared->post_content), $tag);
        if (null === $module || 'publish' !== $shared->post_status) {
            return [];
        }

        // Only the content: Divi 5 shows a Divi 4 module's settings from the
        // page. An older library item has no list, and then its content is
        // synced only when the page's saved_tabs says so.
        $listed = json_decode(self::text(get_post_meta($shared->ID, self::UNSYNCED_META, true)), true);
        $tabs   = self::text(self::attrs($edited)['saved_tabs'] ?? '');
        $synced = ! metadata_exists('post', $shared->ID, self::UNSYNCED_META)
            ? 'all' === $tabs || str_contains($tabs, 'general')
            : ! is_array($listed) || ! in_array('et_pb_content_field', $listed, true);

        return $synced && self::body($held) !== self::body($edited) ? [ 'content' ] : [];
    }

    /**
     * Every linked module in a Divi 4 page with its library post.
     *
     * @return list<array{0:\WP_Post,1:array<mixed>}>
     */
    private static function shortcodes(string $content): array
    {
        if (! str_contains($content, 'global_module=')) {
            return [];
        }
        $found = [];
        $visit = static function (array $nodes) use (&$visit, &$found): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                $shared = self::library_post(self::attrs($node)['global_module'] ?? null);
                if (null !== $shared) {
                    $found[] = [ $shared, $node ];
                    continue;
                }
                $visit(self::part($node, 'children'));
            }
        };
        $visit(WPBakery_Shortcodes::tree($content));

        return $found;
    }

    /**
     * @param array<mixed> $nodes
     * @return array<mixed>|null
     */
    private static function first_tag(array $nodes, string $tag): ?array
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $found = $tag === ($node['tag'] ?? '') ? $node : self::first_tag(self::part($node, 'children'), $tag);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * What a shortcode encloses, without the paths, which change when it moves.
     *
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private static function body(array $node): array
    {
        return [ trim(self::text($node['text'] ?? '')), self::plain(self::part($node, 'children')) ];
    }

    // --------------------------------------------------------------- shared

    /** @param list<string> $unseen */
    private static function error(\WP_Post $shared, array $unseen, string $detach): \WP_Error
    {
        $unseen = array_values(array_unique($unseen));

        return new \WP_Error(
            'divi_global_module',
            sprintf(
                'This is the Divi global module "%1$s" (library post %2$d), shared by every page that uses it. Divi shows the library\'s own value for: %3$s, so changing it inside one page has no effect. Nothing was written. To change it everywhere, edit post %2$d with the same tool. %4$s',
                $shared->post_title,
                $shared->ID,
                implode(', ', array_slice($unseen, 0, 5)),
                $detach
            ),
            [ 'status' => 409, 'library_post_id' => $shared->ID, 'synced' => $unseen ]
        );
    }

    /** @return array{library_post_id:int,title:string,note:string} */
    private static function note(\WP_Post $shared): array
    {
        return [
            'library_post_id' => $shared->ID,
            'title'           => $shared->post_title,
            'note'            => 'Shared by every page that uses it. Edit the library post to change it everywhere.',
        ];
    }

    private static function library_post(mixed $id): ?\WP_Post
    {
        $id   = (int) self::text($id);
        $post = $id > 0 ? get_post($id) : null;

        return $post instanceof \WP_Post && in_array($post->post_type, self::LAYOUT_TYPES, true) ? $post : null;
    }

    /**
     * A node's settings as arrays (the Divi 5 tree holds objects).
     *
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private static function attrs(array $node): array
    {
        $attrs = json_decode((string) wp_json_encode($node['attrs'] ?? []), true);

        return is_array($attrs) ? $attrs : [];
    }

    /**
     * Child nodes as plain values without their paths.
     *
     * @param array<mixed> $nodes
     * @return array<mixed>
     */
    private static function plain(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                $attrs = self::leaves(self::attrs($node));
                ksort($attrs);
                $out[] = [ $node['name'] ?? $node['tag'] ?? '', $attrs, $node['text'] ?? '', self::plain(self::part($node, 'children')) ];
            }
        }

        return $out;
    }

    /**
     * Nested settings as dotted path => value.
     *
     * @param array<mixed> $value
     * @return array<string,mixed>
     */
    private static function leaves(array $value, string $prefix = ''): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $path = $prefix . $key;
            if (is_array($item) && [] !== $item) {
                $out += self::leaves($item, $path . '.');
                continue;
            }
            $out[ $path ] = $item;
        }

        return $out;
    }

    /**
     * @param array<mixed> $was
     * @param array<mixed> $now
     * @return list<string>
     */
    private static function changed_keys(array $was, array $now): array
    {
        $out = [];
        foreach (array_keys($was + $now) as $key) {
            if (array_key_exists($key, $was) !== array_key_exists($key, $now) || $was[ $key ] !== $now[ $key ]) {
                $out[] = (string) $key;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private static function part(array $node, string $key): array
    {
        return is_array($node[ $key ] ?? null) ? $node[ $key ] : [];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
