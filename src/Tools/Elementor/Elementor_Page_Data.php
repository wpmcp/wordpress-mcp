<?php

namespace WPMCP\Tools\Elementor;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Tools\Builders\Elementor_Cache;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read/write access to a page's `_elementor_data` element tree, plus the
 * tree-mutation primitives (find/insert/update/remove by id) shared by every
 * Elementor deep-editing tool.
 *
 * `_elementor_data` is read and written directly as postmeta JSON rather than
 * through Elementor's Document::save(), matching the fallback path Elementor
 * itself uses in non-browser contexts (WP-CLI, REST, and this plugin's own
 * tool calls). Because it is ordinary postmeta on the page post, the existing
 * post snapshot in Safe_Mutation::run() already captures and restores it, so
 * no safety-core change is needed for these edits to be undoable.
 * @api pro
 */
class Elementor_Page_Data
{
    /**
     * Refusal code: the write would add a container element this Elementor cannot render (wpmcp-pro#322).
     *
     * @api pro
     */
    public const CONTAINER_UNAVAILABLE = 'elementor_container_unavailable';

    /** The container_ids() key of a container without an id; no Elementor id can contain a NUL. */
    private const UNIDENTIFIED_CONTAINER = "\0unidentified";

    /** @api pro */
    public const CONTAINER_UNAVAILABLE_MESSAGE = 'Container elements are unavailable in this Elementor installation. Use a section/column layout instead, or ask a site administrator to enable containers where supported.';

    /**
     * The page's element tree. Elementor stores it as a JSON string, but
     * its own reader also accepts the meta as an already decoded array, so
     * that form is read as is. Stored data that is not an element list
     * (JSON that does not decode, a scalar, an object) reads as [] here, as
     * it does in Elementor; corruption() tells a caller that it is not
     * really an empty page.
     * @api pro
     */
    public static function get(int $post_id): array
    {
        $raw = get_post_meta($post_id, '_elementor_data', true);

        if (is_array($raw)) {
            return array_is_list($raw) ? $raw : [];
        }

        if (empty($raw) || ! is_string($raw)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    /**
     * Why the page's stored `_elementor_data` cannot be read as an element
     * tree, or null when it can (absent and empty count as an empty page).
     * get() reads such data as an empty page, so a write based on that read
     * would replace the stored layout with the new elements alone: every
     * tree write refuses while this is not null, and the reads report it.
     * @api pro
     */
    public static function corruption(int $post_id): ?\WP_Error
    {
        $raw = get_post_meta($post_id, '_elementor_data', true);

        if (is_array($raw)) {
            return array_is_list($raw) ? null : self::corrupt($post_id, 'it is stored as an array that is not a list of elements', strlen((string) wp_json_encode($raw)));
        }

        if (null === $raw || false === $raw || (is_string($raw) && '' === trim($raw))) {
            return null;
        }

        if (! is_string($raw)) {
            return self::corrupt($post_id, 'it is stored as a ' . gettype($raw) . ', not as JSON', 0);
        }

        $decoded = json_decode($raw, true);
        if (null === $decoded && JSON_ERROR_NONE !== json_last_error()) {
            return self::corrupt($post_id, 'it is not valid JSON (' . json_last_error_msg() . ')', strlen($raw));
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return self::corrupt($post_id, 'it decodes to a ' . (is_array($decoded) ? 'JSON object' : gettype($decoded)) . ', not a list of elements', strlen($raw));
        }

        return null;
    }

    private static function corrupt(int $post_id, string $why, int $bytes): \WP_Error
    {
        return new \WP_Error(
            'elementor_data_corrupt',
            "Page {$post_id}'s stored Elementor data cannot be read as an element tree: {$why}. "
            . 'Elementor shows such a page as empty, but the stored data is still there and may be recoverable. '
            . 'Nothing was written: an edit now would replace it. Restore the page first (rollback-operation for '
            . 'the change that broke it, list-revisions then restore-revision, or a backup), then read it again.',
            [ 'status' => 409, 'post_id' => $post_id, 'bytes' => $bytes, 'reason' => $why ]
        );
    }

    /**
     * @param array<array-key, mixed>      $elements The tree to store.
     * @param array<array-key, mixed>|null $before The tree before this write,
     *        when the caller already changed the meta on the way (a raw
     *        fallback after Elementor's own save dropped elements); the
     *        stored tree otherwise.
     * @param array<string, list<list<string>>>|null $empty_objects Where the
     *        stored page held empty JSON objects (Elementor_Empty_Objects),
     *        when the caller read them before changing the meta; read from
     *        the stored meta otherwise.
     * @api pro
     */
    public static function save(int $post_id, array $elements, ?array $before = null, ?array $empty_objects = null): void
    {
        // A container this Elementor cannot render is refused before
        // anything is written (wpmcp-pro#322). The tools ask it earlier,
        // before their snapshot; this is the shared backstop.
        $refusal = self::container_refusal($before ?? self::get($post_id), $elements);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused carries a WP_Error, returned to the caller, never echoed.
            throw new Post_Write_Refused($refusal);
        }

        // Elementor's own save runs kses over every string for a user without
        // unfiltered_html; writing the meta directly would skip that. A new
        // string kses would change is refused, nothing written (#1243).
        (new Kses_Safety())->assert_values(self::get($post_id), $elements, 'Elementor page');

        // wp_slash before the write: update_post_meta runs wp_unslash on the
        // value, which would strip the backslashes JSON adds to escape any
        // embedded double quote (e.g. a dynamic-tag "[elementor-tag id=\"..\"]"
        // value), corrupting the stored JSON. Slashing here makes the two cancel.
        // Decoding into arrays turned every stored {} into [], so a write
        // would have stored it back as a list (wpmcp-pro#561): keep them.
        $elements = Elementor_Empty_Objects::restore($elements, $empty_objects ?? Elementor_Empty_Objects::stored_paths($post_id));
        update_post_meta($post_id, '_elementor_data', wp_slash(wp_json_encode($elements)));

        // The render cache and generated CSS still describe the old tree;
        // drop them for this document, as Elementor's own save does.
        Elementor_Cache::invalidate_document($post_id);
    }

    /**
     * Whether this Elementor renders container elements: decided by the
     * element registration itself, the one thing that matters at render
     * time, never by the version, the install history or the experiment
     * flag (wpmcp-pro#322). An Elementor whose container element is not
     * registered stores a container tree but renders nothing of it.
     * @api pro
     */
    public static function containers_available(): bool
    {
        if (! class_exists('\\Elementor\\Plugin') || ! isset(\Elementor\Plugin::$instance) || ! is_object(\Elementor\Plugin::$instance)) {
            return false;
        }
        $manager = \Elementor\Plugin::$instance->elements_manager ?? null;
        if (! is_object($manager) || ! method_exists($manager, 'get_element_types')) {
            return false;
        }

        return null !== $manager->get_element_types('container');
    }

    /**
     * The refusal for a write that would add a container element while
     * containers are unavailable, or null (wpmcp-pro#322). Containers are
     * compared by id as a multiset: one the stored tree does not hold, or
     * one more of an id than it holds, counts as added; so does a stored
     * section rewritten as a container under the same id. Removing, moving
     * or editing an existing container, and writing a document that already
     * holds containers, are never refused here. Section and column trees
     * are never affected. Nothing is converted.
     *
     * @param array<array-key, mixed> $before The stored tree.
     * @param array<array-key, mixed> $after  The tree about to be written.
     * @api pro
     */
    public static function container_refusal(array $before, array $after): ?\WP_Error
    {
        // A multiset comparison: a container id that appears more often in
        // the new tree than in the stored one is an added container, so a
        // payload repeating a stored container's id still counts.
        $stored = array_count_values(self::container_ids($before));
        $added  = [];
        foreach (array_count_values(self::container_ids($after)) as $id => $count) {
            if ($count > ($stored[$id] ?? 0)) {
                // array_count_values turns a numeric id into an int key:
                // strval keeps every reported id a string.
                $added[] = self::UNIDENTIFIED_CONTAINER === $id ? '(no id)' : strval($id);
            }
        }
        if ([] === $added || self::containers_available()) {
            return null;
        }

        return new \WP_Error(
            self::CONTAINER_UNAVAILABLE,
            self::CONTAINER_UNAVAILABLE_MESSAGE,
            [ 'status' => 409, 'element_ids' => $added ]
        );
    }

    /**
     * The ids of every container element in a tree, at any depth, once per
     * occurrence. Every container without an id gets the same key, one
     * bucket, so its count is compared like any id and does not change
     * when elements move: only more containers without an id than stored
     * counts as new.
     *
     * @param array<array-key, mixed> $elements
     * @return array<int, string>
     */
    private static function container_ids(array $elements): array
    {
        $ids = [];
        foreach ($elements as $element) {
            // A tree decoded with objects kept as objects (a mirror restore)
            // is read the same way.
            if (is_object($element)) {
                $element = get_object_vars($element);
            }
            if (! is_array($element)) {
                continue;
            }
            if ('container' === ($element['elType'] ?? null)) {
                $id    = $element['id'] ?? null;
                $ids[] = is_string($id) && '' !== $id ? $id : self::UNIDENTIFIED_CONTAINER;
            }
            if (is_array($element['elements'] ?? null)) {
                $ids = array_merge($ids, self::container_ids($element['elements']));
            }
        }
        return $ids;
    }

    /**
     * Whether Elementor treats the page as built with it (it renders `_elementor_data` only then).
     *
     * @api pro
     */
    public static function is_built_with_elementor(int $post_id): bool
    {
        return (bool) get_post_meta($post_id, '_elementor_edit_mode', true);
    }

    /**
     * Refusal for a page-tree write that would change what the page shows
     * beyond the edit itself (issue #868). Elementor renders `_elementor_data`
     * only once `_elementor_edit_mode` is set, and setting it hides the
     * page's WordPress editor content. A page with no flag and no such
     * content is safe to initialise; one that has content (never opened in
     * Elementor, or switched back to the WordPress editor) is refused, with
     * nothing written, rather than having that content silently replaced.
     * @api pro
     */
    public static function builder_mode_refusal(int $post_id): ?\WP_Error
    {
        if (self::is_built_with_elementor($post_id)) {
            return null;
        }

        $post = get_post($post_id);
        if (! $post || '' === trim((string) $post->post_content)) {
            return null;
        }

        return new \WP_Error(
            'not_an_elementor_page',
            "Page {$post_id} is not built with Elementor and has WordPress editor content, which Elementor would hide once the page becomes an Elementor page. Nothing was written. "
            . 'To keep that content, open the page once in the Elementor editor (Elementor converts it into a Text Editor widget), then re-read it with get-elementor-data and retry. '
            . 'To replace it, clear the content with update-post first, or build a new page with build-page.'
        );
    }

    /**
     * Mark the page as built with Elementor, as Elementor's editor does when
     * a page is first opened in it, so the stored tree renders (issue #868).
     * Called inside the snapshotted mutation, so rollback removes the meta it
     * adds. Leaves a page that already has the flag and version untouched.
     * @api pro
     */
    public static function mark_built_with_elementor(int $post_id): void
    {
        if (! self::is_built_with_elementor($post_id)) {
            // The string, not a boolean, matching Elementor's own write.
            update_post_meta($post_id, '_elementor_edit_mode', 'builder');
        }

        if (defined('ELEMENTOR_VERSION') && '' === (string) get_post_meta($post_id, '_elementor_version', true)) {
            update_post_meta($post_id, '_elementor_version', (string) ELEMENTOR_VERSION);
        }
    }

    /**
     * Recursively find an element by id within a tree, returning a reference
     * to its containing array's entry so callers can mutate it in place.
     * @api pro
     */
    public static function &find(array &$elements, string $id): ?array
    {
        $null = null;

        foreach ($elements as &$element) {
            if (($element['id'] ?? null) === $id) {
                return $element;
            }

            if (! empty($element['elements']) && is_array($element['elements'])) {
                $found = &self::find($element['elements'], $id);
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return $null;
    }

    /**
     * Insert $element as a child of $parent_id, or at the top level when $parent_id is empty.
     *
     * @api pro
     */
    public static function insert(array &$elements, string $parent_id, array $element): bool
    {
        if ('' === $parent_id) {
            $elements[] = $element;
            return true;
        }

        foreach ($elements as &$item) {
            if (($item['id'] ?? null) === $parent_id) {
                if (! isset($item['elements']) || ! is_array($item['elements'])) {
                    $item['elements'] = [];
                }
                $item['elements'][] = $element;
                return true;
            }

            if (! empty($item['elements']) && is_array($item['elements'])) {
                if (self::insert($item['elements'], $parent_id, $element)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @api pro */
    public static function remove(array &$elements, string $id): bool
    {
        foreach ($elements as $index => &$item) {
            if (($item['id'] ?? null) === $id) {
                array_splice($elements, $index, 1);
                return true;
            }

            if (! empty($item['elements']) && is_array($item['elements'])) {
                if (self::remove($item['elements'], $id)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Count every element in the tree, recursively including nested children.
     *
     * @api pro
     */
    public static function count_all(array $elements): int
    {
        $count = 0;

        foreach ($elements as $element) {
            $count++;

            if (! empty($element['elements']) && is_array($element['elements'])) {
                $count += self::count_all($element['elements']);
            }
        }

        return $count;
    }

    /**
     * Merge $settings into the settings of the element with id $id. Keys the
     * patch does not name survive; `__globals__`, `__dynamic__` and
     * independent map controls merge key by key; null removes a key (see
     * Settings_Merge).
     * @api pro
     */
    public static function update_settings(array &$elements, string $id, array $settings): bool
    {
        foreach ($elements as &$item) {
            if (($item['id'] ?? null) === $id) {
                if (! isset($item['settings']) || ! is_array($item['settings'])) {
                    $item['settings'] = [];
                }
                // Bindings and independent map fields merge key by key,
                // and null removes a key (Settings_Merge).
                $item['settings'] = Settings_Merge::apply(
                    $item['settings'],
                    Classic_Dimensions::normalize($settings),
                    Settings_Merge::element_control_types(is_array($item) ? $item : [])
                );
                return true;
            }

            if (! empty($item['elements']) && is_array($item['elements'])) {
                if (self::update_settings($item['elements'], $id, $settings)) {
                    return true;
                }
            }
        }

        return false;
    }
}
