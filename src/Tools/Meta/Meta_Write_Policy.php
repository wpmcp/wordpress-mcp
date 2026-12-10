<?php

declare(strict_types=1);

namespace WPMCP\Tools\Meta;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Tools\Content\Content_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place the generic post meta writers (set-post-meta, the meta
 * argument of create-post and update-post, find-replace-content over
 * meta_keys) ask whether an integration claims a meta key it gates behind
 * its own opt-in.
 *
 * A field plugin that keeps its values as plain post meta (JetEngine) has a
 * write opt-in; without this check, the generic writers would write those
 * same rows while the opt-in is off. The integration answers through the
 * wpmcp_post_meta_write_refusal filter, so this shared class names no
 * integration and ships in every build.
 */
final class Meta_Write_Policy
{
    public const FILTER = 'wpmcp_post_meta_write_refusal';

    /**
     * The refusal for writing $key on a post of $post_type, or null.
     */
    public static function refusal(string $key, string $post_type, int $post_id = 0): ?\WP_Error
    {
        /**
         * Filters whether a generic meta writer may write a post meta key.
         * Return a WP_Error to refuse; nothing is written.
         *
         * @param \WP_Error|null $refusal   Null to allow.
         * @param string         $key       The key as the caller gave it.
         * @param string         $post_type The post's type.
         * @param int            $post_id   The post, 0 when it is not created yet.
         */
        $refusal = apply_filters('wpmcp_post_meta_write_refusal', null, $key, $post_type, $post_id);

        return $refusal instanceof \WP_Error ? $refusal : null;
    }

    /**
     * The refusal a field plugin's callback returns for $key: an
     * opt_in_required error when the key, in any form it may be stored
     * under, is one of $fields (the plugin's field names for the post's
     * type), or null. Callers pass only while their opt-in is off.
     *
     * @param array<string, mixed> $fields Field name => anything.
     */
    public static function field_refusal(string $key, array $fields, string $plugin, string $opt_in, string $post_type, int $post_id): ?\WP_Error
    {
        foreach (Content_Guard::stored_keys($key) as $stored) {
            if (! array_key_exists($stored, $fields)) {
                continue;
            }
            return Opt_In_Required::error(
                sprintf('Meta key "%s" holds the value of the %s field "%s" of post type "%s", and %s field writes are disabled, so nothing was written.', $key, $plugin, $stored, $post_type, $plugin),
                $opt_in,
                '',
                '',
                [ 'status' => 403, 'field' => $stored, 'post_id' => $post_id ]
            );
        }

        return null;
    }

    /**
     * Refuse the whole write when any key is refused, before anything is
     * written or snapshotted.
     *
     * @param list<string> $keys
     * @throws Post_Write_Refused When an integration refuses a key.
     */
    public static function assert_writable(array $keys, string $post_type, int $post_id = 0): void
    {
        foreach ($keys as $key) {
            $refusal = self::refusal($key, $post_type, $post_id);
            if (null !== $refusal) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                throw new Post_Write_Refused($refusal);
            }
        }
    }
}
