<?php

declare(strict_types=1);

namespace WPMCP\Tools\Content;

use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Session_Id;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The CSS of one page (add-scoped-css) on its way through a stage. It is an
 * option of its own, not part of the post, so Post_Stage does not carry it.
 * While published posts are edited through a stage only
 * (Stage_First::covers_posts()), a new stage starts with the page's CSS and
 * publishing brings the CSS back when it changed on the stage. A stage made
 * with that switch off has no marker and is published as before. The store
 * names itself on a filter (wpmcp_page_css_store), so nothing here loads until
 * a stage or a write asks; without one there is no page CSS to carry.
 */
final class Stage_Css
{
    /** On the stage: the hash of the original's CSS when it was staged. */
    public const META = '_wpmcp_stage_css';

    /** The name of this part in diff_stage and in what changed since staging. */
    public const FIELD = 'page_css';

    /**
     * The store of the feature that owns the CSS, or null without one. A
     * class that is not a Page_Css store counts as none.
     *
     * @return class-string<Page_Css>|null
     */
    private static function store(): ?string
    {
        $store = apply_filters('wpmcp_page_css_store', null);
        return is_string($store) && is_subclass_of($store, Page_Css::class) ? $store : null;
    }

    /** The post whose CSS $option holds, or 0. */
    public static function post_of_option(string $option): int
    {
        $store = self::store();
        if (null === $store || 1 !== preg_match('/(\d+)\z/', $option, $m)) {
            return 0;
        }
        return $store::post_option((int) $m[1]) === $option ? (int) $m[1] : 0;
    }

    public static function carry(int $stage_id, int $original_id): void
    {
        $store = self::store();
        if (null === $store || ! Stage_First::covers_posts()) {
            return;
        }
        $css = $store::verified_css($original_id);
        if (null !== $css) {
            $store::write_css($stage_id, $css['css'], $css['rules']);
        }
        add_post_meta($stage_id, self::META, self::hash($original_id), true);
    }

    /** Whether the stage's CSS differs from the original's. */
    public static function differs(int $stage_id, int $original_id): bool
    {
        return '' !== self::base($stage_id) && self::hash($stage_id) !== self::hash($original_id);
    }

    /** Whether the original's CSS changed since it was staged. */
    public static function changed_since(int $stage_id, int $original_id): bool
    {
        $base = self::base($stage_id);
        return '' !== $base && self::hash($original_id) !== $base;
    }

    /**
     * Write the stage's CSS to its original, as a write with its own undo
     * point in the same session.
     *
     * @param array<mixed> $args
     * @return string the undo point's operation id, or '' when there was nothing to write
     */
    public static function publish(int $stage_id, int $original_id, array $args): string
    {
        $store = self::store();
        if (null === $store || ! self::differs($stage_id, $original_id)) {
            return '';
        }
        $css = $store::verified_css($stage_id);
        if (null === $css && $store::has_css($stage_id)) {
            throw new \RuntimeException('The page CSS on the stage was not written by WPMCP, so it cannot be published. Write it again with add-scoped-css. Nothing was published.');
        }
        $out = Safe_Mutation::run(
            [
                'object_type' => 'option',
                'object_id'   => $store::post_option($original_id),
                'session_id'  => Session_Id::of($args),
                'tool_name'   => 'duplicate-post',
                'args'        => $args,
            ],
            static function () use ($store, $original_id, $css): bool {
                $store::write_css($original_id, $css['css'] ?? '', $css['rules'] ?? null);
                return true;
            }
        );
        return is_string($out['operation_id'] ?? null) ? $out['operation_id'] : '';
    }

    /** The original's CSS as stored, for put_back(). */
    public static function stored(int $post_id): mixed
    {
        $store = self::store();
        return null !== $store ? get_option($store::post_option($post_id), null) : null;
    }

    /** Undo a publish() that a later step of the same publish failed. */
    public static function put_back(int $post_id, mixed $stored, bool $published): void
    {
        $store = $published ? self::store() : null;
        if (null !== $store) {
            $store::restore_css($post_id, $stored);
        }
    }

    private static function base(int $stage_id): string
    {
        $base = null !== self::store() ? get_post_meta($stage_id, self::META, true) : '';
        return is_string($base) ? $base : '';
    }

    private static function hash(int $post_id): string
    {
        $store = self::store();
        return null === $store ? '' : md5($store::read_css($post_id));
    }
}
