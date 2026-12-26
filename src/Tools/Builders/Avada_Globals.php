<?php

declare(strict_types=1);

namespace WPMCP\Tools\Builders;

use WPMCP\MCP\Registrar;
use WPMCP\Safety\Post_Write_Refused;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Avada global elements inside a page (wpmcp-pro#1144).
 *
 * A global element is one library post (`fusion_element`) shared by every
 * page that uses it. A page names it with a reference,
 * `[fusion_global id="4"]`, or holds a linked copy: the element's own markup
 * with `fusion_global="4"` on its opening tag. When Avada is loaded it hooks
 * content_save_pre: saving a page with a linked copy writes that copy over
 * the library post, changing every other page, and stores the reference in
 * its place. That second write has no snapshot, so undoing the page would
 * leave the other pages changed.
 *
 * So a write made by a tool never reaches the library through a page
 * (Avada's own `fusion_global_save` filter), and a page write whose linked
 * copy differs from the shared element is refused, naming the library post
 * to edit. Editing that post directly is an ordinary write with its own undo.
 */
final class Avada_Globals
{
    /** Avada asks this before it writes a page's copy over the library post. */
    private const SAVE_FILTER = 'fusion_global_save';

    private const TAG = 'fusion_global';

    private static int $holding = 0;

    public static function register(): void
    {
        add_filter(self::SAVE_FILTER, [self::class, 'may_save'], PHP_INT_MAX);
    }

    /** Whether Avada may write the library from the page being saved: never while a tool writes. */
    public static function may_save(mixed $allowed): mixed
    {
        return self::$holding > 0 || Registrar::current_call() > 0 ? false : $allowed;
    }

    /**
     * Run a content write that leaves Avada's library posts alone, also
     * outside a tool call.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public static function holding(callable $write): mixed
    {
        ++self::$holding;
        try {
            return $write();
        } finally {
            --self::$holding;
        }
    }

    /**
     * Refuse new page content whose linked copy of a global element is
     * neither the shared element as it stands nor a copy the page already
     * holds. A link to a post that is not a library element is not checked.
     *
     * @param array<mixed> $postarr Slashed, as wp_update_post() expects.
     * @throws Post_Write_Refused
     */
    public static function assert_row_writable(array $postarr): void
    {
        $id = $postarr['ID'] ?? null;
        self::assert_content_writable(is_numeric($id) ? (int) $id : 0, self::text(wp_unslash($postarr['post_content'] ?? '')));
    }

    /**
     * The same for unslashed content.
     *
     * @throws Post_Write_Refused
     */
    public static function assert_content_writable(int $post_id, string $content): void
    {
        if (! str_contains($content, self::TAG . '=')) {
            return;
        }
        $post   = get_post($post_id);
        $before = $post instanceof \WP_Post ? self::copies($post->post_content) : [];
        foreach (self::copies($content) as [ $id, $copy ]) {
            $shared = self::library_post($id);
            if (null === $shared || in_array([ $id, $copy ], $before, true) || self::unlinked(Avada_Shortcodes::tree($shared->post_content)) === $copy) {
                continue;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused(self::refusal($shared));
        }
    }

    /**
     * Why an element operation must not run, or null: a reference has no
     * settings of its own, and Avada ignores any written on it.
     *
     * @param array<mixed> $args
     */
    public static function operation_refusal(string $content, string $operation, array $args): ?\WP_Error
    {
        if ('update' !== $operation) {
            return null;
        }
        $node = self::at(Avada_Shortcodes::tree($content), self::text($args['path'] ?? ''));
        if (self::TAG !== ($node['tag'] ?? '') || (! isset($args['text']) && [ 'id' ] === array_keys(self::part($args, 'attrs')))) {
            return null;
        }
        $shared = self::library_post(self::linked_id($node));

        return null === $shared ? null : self::refusal($shared);
    }

    /**
     * A page's tree with every global element marked: which library post it
     * is, so a caller edits that instead.
     *
     * @param array<mixed> $tree
     * @return array<mixed>
     */
    public static function mark(array $tree): array
    {
        foreach ($tree as &$node) {
            if (! is_array($node)) {
                continue;
            }
            $shared = self::library_post(self::linked_id($node));
            if (null !== $shared) {
                $node['global'] = [
                    'library_post_id' => $shared->ID,
                    'title'           => $shared->post_title,
                    'note'            => 'Shared by every page that uses it. Edit the library post to change it everywhere.',
                ];
            }
            if (isset($node['children'])) {
                $node['children'] = self::mark(self::part($node, 'children'));
            }
        }

        return $tree;
    }

    private static function refusal(\WP_Post $shared): \WP_Error
    {
        return new \WP_Error(
            'avada_global_element',
            sprintf(
                'This is the Avada global element "%1$s" (library post %2$d), shared by every page that uses it, so it cannot be changed inside one page. Nothing was written. To change it everywhere, edit post %2$d with the same tool. To change only this page, use a copy without the fusion_global attribute.',
                $shared->post_title,
                $shared->ID
            ),
            [ 'status' => 409, 'library_post_id' => $shared->ID ]
        );
    }

    private static function library_post(int $id): ?\WP_Post
    {
        $post = $id > 0 ? get_post($id) : null;

        return $post instanceof \WP_Post && 'fusion_element' === $post->post_type ? $post : null;
    }

    /**
     * The library post an element names, as a reference or as a linked copy, or 0.
     *
     * @param array<mixed> $node
     */
    private static function linked_id(array $node): int
    {
        return (int) self::text(self::part($node, 'attrs')[ self::TAG === ($node['tag'] ?? '') ? 'id' : self::TAG ] ?? '');
    }

    /**
     * An element's attributes or children, or none.
     *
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

    /**
     * Every linked copy in the content, as the library id and the copy's own
     * tree without the link. Compared as trees, since writing an attribute
     * re-writes the whole tag.
     *
     * @return array<int,array{0:int,1:array<mixed>}>
     */
    private static function copies(string $content): array
    {
        $found = [];
        $visit = static function (array $nodes) use (&$visit, &$found, $content): void {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (isset(self::part($node, 'attrs')[ self::TAG ])) {
                    $found[] = [ self::linked_id($node), self::unlinked(Avada_Shortcodes::tree(Avada_Shortcodes::markup($content, self::text($node['path'] ?? '')))) ];
                }
                $visit(self::part($node, 'children'));
            }
        };
        if (str_contains($content, self::TAG . '=')) {
            $visit(Avada_Shortcodes::tree($content));
        }

        return $found;
    }

    /**
     * @param array<mixed> $tree
     * @return array<mixed>
     */
    private static function unlinked(array $tree): array
    {
        if (is_array($tree[0] ?? null)) {
            $attrs = self::part($tree[0], 'attrs');
            unset($attrs[ self::TAG ]);
            ksort($attrs);
            $tree[0]['attrs'] = $attrs;
        }

        return $tree;
    }

    /**
     * @param array<mixed> $nodes
     * @return array<mixed>|null
     */
    private static function at(array $nodes, string $path): ?array
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $here = self::text($node['path'] ?? '');
            if ($path === $here) {
                return $node;
            }
            if (str_starts_with($path, $here . '.')) {
                return self::at(self::part($node, 'children'), $path);
            }
        }

        return null;
    }
}
