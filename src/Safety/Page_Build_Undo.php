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
 * Whether the page a 'page_build' undo point names is still the page the
 * build created, and whether anyone changed it since (wpmcp-pro#326).
 *
 * A 'page_build' row records what build-page (or apply-change-set) CREATED,
 * so its undo deletes the page permanently. Two questions decide whether it
 * may:
 *
 * - Identity: is the post at the id still the page the build made? The
 *   same stable check as a post restore (Rollback_Service::is_same_post(),
 *   issue #589): post_date_gmt is fixed at creation, except for a draft with
 *   a floating date (the zero date), whose first publish stamps it. For such
 *   a draft the post type stands in, as for create-post (issue #756): an id
 *   is only ever reclaimed by an explicit import_id after the original row
 *   was deleted. A post that fails the check is RECLAIMED, and no undo, in
 *   any mode, ever deletes it.
 * - Change: was the page published or edited since? Build_Page records the
 *   page's whole-object fingerprint (Conflict_State::fingerprint()) when it
 *   is done, so any later change outside the volatile caches is seen.
 *   Undo points recorded before this (2.1.0) carry no fingerprint; for them
 *   a draft whose date was stamped since is still seen as published, and
 *   other edits are not detectable.
 *
 * A change is an intervening change in the 2.1.0 conflict model
 * (Rollback_Conflicts): strict refuses, non_conflicting skips, and only an
 * approved force deletes the page, after saving it as a recovery snapshot.
 */
final class Page_Build_Undo
{
    public const TYPE = 'page_build';

    /** The snapshot data key of the page's fingerprint when the build was done. */
    public const FINGERPRINT_KEY = 'page_fingerprint';

    /** The snapshot data key of the attachments the build imported: list of id and post_date_gmt. */
    public const MEDIA_KEY = 'created_media';

    /** The page is the one the build created, and nothing shows it changed. */
    public const SAME = 'same';

    /** The page is the one the build created, published since it was created as a draft. */
    public const PUBLISHED = 'published';

    /** The page is the one the build created, changed since (fingerprint). */
    public const EDITED = 'edited';

    /** Another post holds the id now. */
    public const RECLAIMED = 'reclaimed';

    private const ZERO_DATE = '0000-00-00 00:00:00';

    /**
     * The data of a 'page_build' undo point for a page just created.
     * $fingerprint is false for a writer that still changes the page after
     * the row is saved (apply-change-set writes meta and terms after it), so
     * a fingerprint would not hold what the build left.
     *
     * @param array<array-key, mixed> $menu_item_ids
     * @param list<int>               $created_media Attachments imported for this page, deleted by its undo.
     * @return array<string, mixed>
     */
    public static function data(int $post_id, array $menu_item_ids, bool $fingerprint = true, array $created_media = []): array
    {
        clean_post_cache($post_id);
        $post = get_post($post_id);
        $data = [
            'post_id'       => $post_id,
            'post_type'     => $post instanceof \WP_Post ? $post->post_type : null,
            'post_date_gmt' => $post instanceof \WP_Post ? $post->post_date_gmt : null,
            'menu_item_ids' => array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $menu_item_ids)),
        ];
        foreach ($created_media as $media_id) {
            $media = get_post($media_id);
            if ($media instanceof \WP_Post && 'attachment' === $media->post_type) {
                $data[ self::MEDIA_KEY ][] = [ 'id' => $media_id, 'post_date_gmt' => $media->post_date_gmt ];
            }
        }
        if ($fingerprint && $post instanceof \WP_Post) {
            $data[ self::FINGERPRINT_KEY ] = Conflict_State::fingerprint('post', $post_id);
        }
        return $data;
    }

    /**
     * The attachments the build imported that are still the ones it
     * imported: a post that reclaimed an id, or is no attachment, is not one.
     *
     * @param array<array-key, mixed> $snapshot
     * @return list<int>
     */
    public static function media_ids(array $snapshot): array
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $ids  = [];
        foreach (is_array($data[ self::MEDIA_KEY ] ?? null) ? $data[ self::MEDIA_KEY ] : [] as $entry) {
            if (! is_array($entry) || ! is_numeric($entry['id'] ?? null) || (int) $entry['id'] <= 0) {
                continue;
            }
            $id   = (int) $entry['id'];
            $post = get_post($id);
            if ($post instanceof \WP_Post && 'attachment' === $post->post_type && ($entry['post_date_gmt'] ?? null) === $post->post_date_gmt) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Whether $current is the page the undo point recorded: SAME, PUBLISHED
     * or RECLAIMED. Edits are not read here (state() adds them).
     *
     * @param array<array-key, mixed> $data The snapshot data.
     */
    public static function identity(array $data, \WP_Post $current): string
    {
        $type = $data['post_type'] ?? null;
        if (is_string($type) && '' !== $type && $type !== $current->post_type) {
            return self::RECLAIMED;
        }
        $recorded = $data['post_date_gmt'] ?? null;
        if (self::ZERO_DATE === $recorded) {
            return self::ZERO_DATE === $current->post_date_gmt ? self::SAME : self::PUBLISHED;
        }
        return $recorded === $current->post_date_gmt ? self::SAME : self::RECLAIMED;
    }

    /**
     * identity(), and for the page the build created, whether its
     * fingerprint shows a change since: SAME, PUBLISHED, EDITED or
     * RECLAIMED, or null when the post is gone.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function state(array $snapshot): ?string
    {
        $current = self::current($snapshot);
        if (null === $current) {
            return null;
        }
        $data     = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $identity = self::identity($data, $current);
        if (self::SAME !== $identity) {
            return $identity;
        }
        $recorded = self::recorded_fingerprint($snapshot);
        if (null !== $recorded && ! hash_equals($recorded, (string) self::fingerprint($snapshot))) {
            return self::EDITED;
        }
        return self::SAME;
    }

    /** @param array<array-key, mixed> $snapshot */
    public static function post_id(array $snapshot): int
    {
        $id = $snapshot['object_id'] ?? 0;
        return is_numeric($id) ? (int) $id : 0;
    }

    /** @param array<array-key, mixed> $snapshot */
    public static function current(array $snapshot): ?\WP_Post
    {
        $post_id = self::post_id($snapshot);
        $post    = $post_id > 0 ? get_post($post_id) : null;
        return $post instanceof \WP_Post ? $post : null;
    }

    /**
     * The page's fingerprint now.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function fingerprint(array $snapshot): ?string
    {
        return Conflict_State::fingerprint('post', self::post_id($snapshot));
    }

    /**
     * The page's fingerprint as the build left it, or null for an undo
     * point recorded without one (2.1.0, apply-change-set).
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function recorded_fingerprint(array $snapshot): ?string
    {
        $data = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $hash = $data[ self::FINGERPRINT_KEY ] ?? null;
        return is_string($hash) ? $hash : null;
    }

    /** The short name of a change, as a refusal and a preview name it. */
    public static function change(string $state): string
    {
        return self::PUBLISHED === $state ? 'published after it was created' : 'edited after it was created';
    }

    /**
     * The warning of an undo that left a reclaimed id untouched, or null
     * when the post is not reclaimed.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function reclaimed_refusal(array $snapshot): ?string
    {
        if (self::RECLAIMED !== self::state($snapshot)) {
            return null;
        }
        return self::reclaimed_message(self::post_id($snapshot));
    }

    public static function reclaimed_message(int $post_id): string
    {
        return "Post {$post_id} is not the page this build created (the id was reclaimed by another post); it was left untouched.";
    }

    /** The warning of an undo that met a changed page it was not forced over. */
    public static function changed_message(int $post_id, string $state): string
    {
        return sprintf(
            'Post %d is the page this build created, but it was %s, so it was left untouched. Undo the later operations on it first, newest first, or roll back with mode "force" to delete it after a site manager approves.',
            $post_id,
            self::change($state)
        );
    }
}
