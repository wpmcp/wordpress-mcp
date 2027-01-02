<?php

namespace WPMCP\Tools\I18n;

use WPMCP\Safety\Conflict_State;
use WPMCP\Safety\Edit_Lock;
use WPMCP\Safety\Live_Post_Guard;
use WPMCP\Safety\Mutation_Failed;
use WPMCP\Safety\Object_Lock;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Revision_Target;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Session_Id;
use WPMCP\Safety\Snapshot;
use WPMCP\Safety\Snapshot_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Link a set of posts as translations of one another, given a list of
 * {language, post_id} pairs, via I18n_Adapter::link_post_translations().
 *
 * The link changes every post in the list, and on Polylang also the posts an
 * earlier group held that the new one leaves out. Each of them gets its own
 * undo point, linked from the first post's, which is the operation this tool
 * answers with: rollback-operation on it undoes them all as one
 * (wpmcp-pro#1180). The group itself is not part of a post, so the undo
 * points also hold each post's place in its group (Translation_Links).
 *
 * The WPML path is best-effort and untested against a real WPML install (WPML
 * is a paid plugin not available from wordpress.org).
 */
class Link_Post_Translations
{
    /** The name its undo points are recorded under. Snapshot_Store finds the linked groups by it. */
    private const TOOL = Snapshot_Store::LINKED_GROUP_TOOL;

    public function handle(array $args): array
    {
        $translations = $args['translations'] ?? null;
        if (! is_array($translations) || [] === $translations) {
            throw new \InvalidArgumentException('A non-empty translations list is required.');
        }

        $map = [];
        foreach ($translations as $entry) {
            $language = (string) ($entry['language'] ?? '');
            $post_id  = (int) ($entry['post_id'] ?? 0);
            if ('' === $language || $post_id <= 0) {
                throw new \InvalidArgumentException('Each translation needs a language and a post_id.');
            }
            $map[$language] = $post_id;
        }

        $post_ids = Translation_Links::reached_by(array_values($map));
        $out      = Object_Lock::hold(
            array_map(static fn (int $id): array => [ 'post', $id ], $post_ids),
            fn (): array => $this->link($map, $post_ids, $args)
        );

        return [
            'primary_post_id' => $post_ids[0],
            'translations'    => I18n_Adapter::get_post_translations($post_ids[0]),
            'operation_id'    => $out['operation_id'],
            'recoverable'     => true,
        ];
    }

    /**
     * Link with every post's lock held.
     *
     * @param array<string, int>   $map
     * @param list<int>            $post_ids The first post of $map, then every other post the link may move.
     * @param array<mixed>         $args     The call's arguments.
     * @return array<mixed>
     */
    private function link(array $map, array $post_ids, array $args): array
    {
        if (Translation_Links::reached_by(array_values($map)) !== $post_ids) {
            throw new Mutation_Failed('The translation groups of these posts changed while this call waited. Nothing was changed. Read them again and retry.');
        }
        array_map([ self::class, 'assert_editable' ], $post_ids);
        $primary  = $post_ids[0];
        $post_ids = array_slice($post_ids, 1);

        $session      = is_string($args['session_id'] ?? null) ? $args['session_id'] : Session_Id::SHARED;
        $operation_id = wp_generate_uuid4();
        $places       = [ $primary => Translation_Links::place($primary) ];
        $linked       = [];
        try {
            foreach ($post_ids as $post_id) {
                $places[ $post_id ] = Translation_Links::place($post_id);
                $snapshot           = Snapshot::capture('post', $post_id);
                $snapshot['data']   = self::undo_data([ $places[ $post_id ] ]) + (array) $snapshot['data'];
                $linked_operation   = wp_generate_uuid4();
                Snapshot_Store::save($linked_operation, $session, $snapshot, self::TOOL, hash('sha256', (string) wp_json_encode($args)));
                $linked[ $linked_operation ] = $post_id;
            }

            return Safe_Mutation::run(
                [
                    'object_type'         => 'post',
                    'object_id'           => $primary,
                    'session_id'          => $session,
                    'tool_name'           => self::TOOL,
                    'args'                => $args,
                    'operation_id'        => $operation_id,
                    'extra_snapshot_data' => [ Snapshot_Store::LINKED_GROUP_KEY => array_keys($linked) ] + self::undo_data(array_values($places)),
                ],
                static function () use ($map): void {
                    I18n_Adapter::link_post_translations($map);
                }
            );
        } finally {
            // Without the first post's undo point nothing was written, so no
            // other one may describe a change.
            $started = null !== Snapshot_Store::id_for_operation($operation_id);
            foreach ($linked as $linked_operation => $post_id) {
                if ($started && ! Translation_Links::same($places[ $post_id ], Translation_Links::place($post_id))) {
                    Conflict_State::record_after($linked_operation, 'post', $post_id);
                    Edit_Lock::note_written($post_id);
                } else {
                    Snapshot_Store::delete_operation($linked_operation);
                }
            }
        }
    }

    /**
     * What an undo point holds beside its post: the places to put back, and
     * that the multilingual plugin must not copy the post over its
     * translations while it goes back.
     *
     * @param list<array<string, mixed>|null> $places
     * @return array<string, mixed>
     */
    private static function undo_data(array $places): array
    {
        $places = array_values(array_filter($places, static fn (?array $place): bool => null !== $place));

        return [] === $places ? [] : [ Translation_Links::KEY => $places, 'hold_translation_sync' => true ];
    }

    /**
     * Every post the link moves has to be one the caller may edit, also one
     * the call does not name: it loses its links. Asked for all of them
     * before anything is written.
     *
     * @throws Post_Write_Refused
     */
    private static function assert_editable(int $post_id): void
    {
        if (null === get_post($post_id)) {
            throw new \InvalidArgumentException(sprintf('Post %d does not exist.', absint($post_id)));
        }
        Revision_Target::assert_target('post', $post_id);
        if (get_current_user_id() > 0 && ! current_user_can('edit_post', $post_id)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
            throw new Post_Write_Refused(new \WP_Error('post_not_editable', sprintf('You cannot edit post %d, and this would change its translation links. Nothing was changed.', $post_id), [ 'status' => 403 ]));
        }
        Live_Post_Guard::assert_target('post', $post_id);
        Edit_Lock::assert_writable($post_id);
    }
}
