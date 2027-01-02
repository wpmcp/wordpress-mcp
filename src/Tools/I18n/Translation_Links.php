<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\I18n).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\I18n).

namespace WPMCP\Tools\I18n;

use WPMCP\Safety\Mutation_Failed;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The place a post holds in its translation group, and putting it back
 * there (wpmcp-pro#1180).
 *
 * Polylang keeps a group as a 'post_translations' term: every member is
 * filed under it, and its description is a serialized map of language => post
 * id. A post undo point holds the first half only, and linking posts rewrites
 * the second half and can delete the term, so link-post-translations saves
 * what place() answers for every post it may move.
 *
 * The terms are written directly, not through Polylang, so an undo also works
 * in a request where Polylang did not load its API, and a term it deleted
 * comes back at its own id. WPML keeps the group as a number (the trid) and
 * is asked through its own hooks; that path is best-effort, untested against
 * a real WPML.
 *
 * @phpstan-type Place array{plugin: string, post_id: int, language: string, term?: array<string, mixed>|null, trid?: int|null, source?: string|null}
 */
final class Translation_Links
{
    /** The snapshot data key holding a list of places. Rollback_Service reads it under the same string. */
    public const KEY = 'translation_links';

    private const TAXONOMY = 'post_translations';

    /**
     * Where the post is linked now, or null when no multilingual plugin keeps groups here.
     *
     * @return Place|null
     */
    public static function place(int $post_id): ?array
    {
        $plugin = I18n_Adapter::active_plugin();
        if ('polylang' === $plugin && taxonomy_exists(self::TAXONOMY)) {
            $term = self::group_of($post_id);

            return [
                'plugin'   => 'polylang',
                'post_id'  => $post_id,
                'language' => null === $term ? '' : (string) array_search($post_id, self::members($term->description), true),
                'term'     => null === $term ? null : [
                    'term_id'          => $term->term_id,
                    'term_taxonomy_id' => $term->term_taxonomy_id,
                    'name'             => $term->name,
                    'slug'             => $term->slug,
                    'description'      => $term->description,
                ],
            ];
        }
        if ('wpml' === $plugin) {
            $type = 'post_' . get_post_type($post_id);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading WPML's own filter, not defining a hook.
            $trid = apply_filters('wpml_element_trid', null, $post_id, $type);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading WPML's own filter, not defining a hook.
            $details = apply_filters('wpml_element_language_details', null, [ 'element_id' => $post_id, 'element_type' => $type ]);
            $source  = is_object($details) ? ($details->source_language_code ?? null) : null;

            return [
                'plugin'   => 'wpml',
                'post_id'  => $post_id,
                'language' => I18n_Adapter::get_post_language($post_id),
                'trid'     => is_numeric($trid) ? (int) $trid : null,
                'source'   => is_string($source) && '' !== $source ? $source : null,
            ];
        }

        return null;
    }

    /**
     * Every post that linking these may move: the posts themselves, and on
     * Polylang each member of a group one of them is in, since Polylang
     * unlinks the members the new group leaves out.
     *
     * @param list<int> $post_ids
     * @return list<int> $post_ids first, in their order.
     */
    public static function reached_by(array $post_ids): array
    {
        $reached = $post_ids;
        foreach ($post_ids as $post_id) {
            $description = self::place($post_id)['term']['description'] ?? '';
            foreach (self::members(is_string($description) ? $description : '') as $member) {
                if (null !== get_post($member)) {
                    $reached[] = $member;
                }
            }
        }

        return array_values(array_unique($reached));
    }

    /**
     * Whether two places of one post are the same group and language.
     *
     * @param Place|null $one
     * @param Place|null $other
     */
    public static function same(?array $one, ?array $other): bool
    {
        $key = static fn (?array $place): array => [ $place['language'] ?? '', $place['term']['term_id'] ?? 0, $place['trid'] ?? 0 ];

        return $key($one) === $key($other);
    }

    /**
     * Put posts back in the places they held. All of them first leave the
     * group they are in now, so no place is still taken by another of them.
     * A post linked into one of these groups since stays in it.
     *
     * Hooked on wpmcp_rollback_translation_links.
     *
     * @param mixed $warnings What earlier callbacks answered.
     * @param mixed $places   A list of place() answers.
     * @return list<string> What could not be put back.
     * @throws Mutation_Failed When the multilingual plugin that kept the groups is not active.
     */
    public static function restore(mixed $warnings, mixed $places): array
    {
        $warnings = is_array($warnings) ? array_values(array_filter($warnings, 'is_string')) : [];
        $moved    = [];
        foreach (is_array($places) ? $places : [] as $place) {
            if (! self::is_place($place) || null === get_post($place['post_id'])) {
                continue;
            }
            $now = self::place($place['post_id']);
            if (null === $now || $now['plugin'] !== $place['plugin']) {
                throw new Mutation_Failed(sprintf(
                    'The translation links were made with %s, which is not active, so they cannot be put back. Activate it and run the undo again.',
                    'wpml' === $place['plugin'] ? 'WPML' : 'Polylang'
                ));
            }
            if (! self::same($place, $now)) {
                $moved[] = $place;
            }
        }
        foreach ($moved as $place) {
            if ('polylang' === $place['plugin']) {
                self::leave_group($place['post_id']);
            }
        }
        foreach ($moved as $place) {
            if ('polylang' !== $place['plugin']) {
                self::set_wpml_place($place);
                continue;
            }
            $warning = self::join_group($place);
            if (null !== $warning) {
                $warnings[] = $warning;
            }
        }

        return $warnings;
    }

    /** @phpstan-assert-if-true Place $place */
    private static function is_place(mixed $place): bool
    {
        return is_array($place) && is_string($place['plugin'] ?? null) && is_int($place['post_id'] ?? null) && is_string($place['language'] ?? null);
    }

    private static function group_of(int $post_id): ?\WP_Term
    {
        $terms = wp_get_object_terms($post_id, self::TAXONOMY);
        $term  = is_array($terms) ? reset($terms) : false;

        return $term instanceof \WP_Term ? $term : null;
    }

    /**
     * A group's stored map, less anything that is no post id.
     *
     * @return array<string, int>
     */
    private static function members(string $description): array
    {
        $members = [];
        foreach (self::stored_map($description) as $language => $post_id) {
            if (is_numeric($post_id) && (int) $post_id > 0) {
                $members[ (string) $language ] = (int) $post_id;
            }
        }

        return $members;
    }

    /** @return array<array-key, mixed> */
    private static function stored_map(string $description): array
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- the multilingual plugin's own stored format; allowed_classes:false never builds an object.
        $map = is_serialized($description) ? unserialize($description, [ 'allowed_classes' => false ]) : null;

        return is_array($map) ? $map : [];
    }

    /** Take the post out of the group it is in, and delete a group that leaves without posts, as Polylang does. */
    private static function leave_group(int $post_id): void
    {
        $term = self::group_of($post_id);
        if (null === $term) {
            return;
        }
        wp_remove_object_terms($post_id, $term->term_id, self::TAXONOMY);
        $map = array_filter(self::stored_map($term->description), static fn (mixed $id): bool => ! is_numeric($id) || (int) $id !== $post_id);
        if ([] === array_filter($map, 'is_numeric')) {
            wp_delete_term($term->term_id, self::TAXONOMY);
            return;
        }
        self::store_map($term->term_id, $map);
    }

    /**
     * @param Place $place
     * @return string|null Why the post stays unlinked, if it does.
     */
    private static function join_group(array $place): ?string
    {
        $was = $place['term'] ?? null;
        if (null === $was || '' === $place['language']) {
            return null;
        }
        $term_id  = self::int($was['term_id'] ?? 0);
        $captured = self::stored_map(self::text($was['description'] ?? ''));
        $term     = get_term($term_id, self::TAXONOMY);
        if ($term instanceof \WP_Term) {
            $map = self::stored_map($term->description);
        } else {
            if (! self::bring_back($was)) {
                return sprintf('Post %d could not be put back in its translation group: the group could not be stored again.', $place['post_id']);
            }
            $map = array_filter($captured, static fn (mixed $id): bool => ! is_numeric($id));
        }
        $holder = self::int($map[ $place['language'] ] ?? 0);
        if ($holder > 0 && $holder !== $place['post_id'] && null !== get_post($holder)) {
            return sprintf('Post %1$d was not put back in its translation group: post %2$d has been linked there as the %3$s version since.', $place['post_id'], $holder, $place['language']);
        }
        $map[ $place['language'] ] = $place['post_id'];
        // In the order the group had, so an undone group reads as it did.
        self::store_map($term_id, array_replace(array_intersect_key($captured, $map), $map));
        wp_set_object_terms($place['post_id'], [ $term_id ], self::TAXONOMY);

        return null;
    }

    /**
     * Store a deleted group term again at its own ids, which no core API does.
     *
     * @param array<string, mixed> $was
     */
    private static function bring_back(array $was): bool
    {
        $db  = self::db();
        $row = [ 'term_id' => self::int($was['term_id'] ?? 0), 'name' => self::text($was['name'] ?? ''), 'slug' => self::text($was['slug'] ?? '') ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a deleted term returns at its own id; store_map() cleans the cache.
        $stored = 1 === $db->insert($db->terms, $row);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
        $filed = $stored && 1 === $db->insert($db->term_taxonomy, [ 'term_taxonomy_id' => self::int($was['term_taxonomy_id'] ?? 0), 'term_id' => $row['term_id'], 'taxonomy' => self::TAXONOMY, 'description' => '' ]);
        clean_term_cache([ $row['term_id'] ], self::TAXONOMY);

        return $filed;
    }

    /**
     * Written directly, not through wp_update_term()'s description filters,
     * so the other entries stay byte for byte.
     *
     * @param array<array-key, mixed> $map
     */
    private static function store_map(int $term_id, array $map): void
    {
        $db = self::db();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- clean_term_cache() below invalidates.
        $db->update($db->term_taxonomy, [ 'description' => maybe_serialize($map) ], [ 'term_id' => $term_id, 'taxonomy' => self::TAXONOMY ]);
        clean_term_cache([ $term_id ], self::TAXONOMY);
        foreach ($map as $post_id) {
            if (is_numeric($post_id)) {
                clean_object_term_cache((int) $post_id, (string) get_post_type((int) $post_id));
            }
        }
    }

    /** @param Place $place */
    private static function set_wpml_place(array $place): void
    {
        do_action(
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- invoking WPML's own action API, not defining a hook.
            'wpml_set_element_language_details',
            [
                'element_id'           => $place['post_id'],
                'element_type'         => 'post_' . get_post_type($place['post_id']),
                'trid'                 => $place['trid'] ?? null,
                'language_code'        => $place['language'],
                'source_language_code' => $place['source'] ?? null,
            ]
        );
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function db(): \wpdb
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }

        return $db;
    }
}
