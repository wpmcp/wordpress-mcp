<?php

declare(strict_types=1);

namespace WPMCP\Tools\Content;

use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Session_Id;
use WPMCP\Tools\CustomCode\Custom_Code_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The CSS of one page (add-scoped-css) on its way through a stage. It is an
 * option of its own, not part of the post, so Post_Stage does not carry it.
 * While published posts are edited through a stage only
 * (Stage_First::covers_posts()), a new stage starts with the page's CSS and
 * publishing brings the CSS back when it changed on the stage. A stage made
 * with that switch off has no marker and is published as before.
 */
final class Stage_Css
{
    /** On the stage: the hash of the original's CSS when it was staged. */
    public const META = '_wpmcp_stage_css';

    /** The name of this part in diff_stage and in what changed since staging. */
    public const FIELD = 'page_css';

    public static function carry(int $stage_id, int $original_id): void
    {
        if (! class_exists(Custom_Code_Store::class) || ! Stage_First::covers_posts()) {
            return;
        }
        $css = Custom_Code_Store::verified_css($original_id);
        if (null !== $css) {
            Custom_Code_Store::write_css($stage_id, $css['css'], $css['rules']);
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
        if (! self::differs($stage_id, $original_id)) {
            return '';
        }
        $css = Custom_Code_Store::verified_css($stage_id);
        if (null === $css && Custom_Code_Store::has_css($stage_id)) {
            throw new \RuntimeException('The page CSS on the stage was not written by WPMCP, so it cannot be published. Write it again with add-scoped-css. Nothing was published.');
        }
        $out = Safe_Mutation::run(
            [
                'object_type' => 'option',
                'object_id'   => Custom_Code_Store::post_option($original_id),
                'session_id'  => Session_Id::of($args),
                'tool_name'   => 'duplicate-post',
                'args'        => $args,
            ],
            static function () use ($original_id, $css): bool {
                Custom_Code_Store::write_css($original_id, $css['css'] ?? '', $css['rules'] ?? null);
                return true;
            }
        );
        return is_string($out['operation_id'] ?? null) ? $out['operation_id'] : '';
    }

    /** The original's CSS as stored, for put_back(). */
    public static function stored(int $post_id): mixed
    {
        return class_exists(Custom_Code_Store::class) ? get_option(Custom_Code_Store::post_option($post_id), null) : null;
    }

    /** Undo a publish() that a later step of the same publish failed. */
    public static function put_back(int $post_id, mixed $stored, bool $published): void
    {
        if (! $published) {
            return;
        }
        if (null === $stored) {
            Custom_Code_Store::delete_css($post_id);
            return;
        }
        update_option(Custom_Code_Store::post_option($post_id), $stored, false);
    }

    private static function base(int $stage_id): string
    {
        $base = class_exists(Custom_Code_Store::class) ? get_post_meta($stage_id, self::META, true) : '';
        return is_string($base) ? $base : '';
    }

    private static function hash(int $post_id): string
    {
        return md5(Custom_Code_Store::read_css($post_id));
    }
}
