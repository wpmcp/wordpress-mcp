<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Shared helpers for the Elementor template library (`elementor_library` CPT).
 *
 * A template is an ordinary post whose element tree lives in `_elementor_data`,
 * tagged with `_elementor_template_type` and the `elementor_library_type`
 * taxonomy. Creating one destroys nothing, so template creation is not routed
 * through Safe_Mutation (mirroring create-post); applying a template mutates a
 * page and goes through Element_Tree::write snapshot-first.
 * @api pro
 */
final class Elementor_Template_Data
{
    /** @api pro */
    public const POST_TYPE = 'elementor_library';

    /**
     * Template types Elementor's library recognizes.
     *
     * @api pro
     */
    public const VALID_TYPES = [
        'page', 'section', 'container', 'widget', 'popup',
        'header', 'footer', 'single', 'single-post', 'single-page',
        'archive', 'loop-item', 'search-results', 'error-404',
        'product', 'product-archive',
    ];

    /**
     * Template types that are theme-builder LOCATIONS (vs. page/section/widget/popup).
     * product and product-archive are Elementor Pro's WooCommerce single
     * product and product archive templates.
     * @api pro
     */
    public const THEME_TYPES = [
        'header', 'footer', 'single', 'single-post', 'single-page',
        'archive', 'loop-item', 'search-results', 'error-404',
        'product', 'product-archive',
    ];

    /** @api pro */
    public static function is_template(int $id): bool
    {
        return $id > 0 && self::POST_TYPE === get_post_type($id);
    }

    /** @api pro */
    public static function is_theme_type(string $type): bool
    {
        return in_array(sanitize_key($type), self::THEME_TYPES, true);
    }

    /**
     * Whether only Elementor Pro renders templates of $type: the theme-builder
     * locations and popups. Free Elementor renders page, section, container
     * and widget templates.
     * @api pro
     */
    public static function is_pro_type(string $type): bool
    {
        $type = sanitize_key($type);
        return 'popup' === $type || in_array($type, self::THEME_TYPES, true);
    }

    /**
     * Normalize display conditions to Elementor's slash-string format. Accepts
     * arrays of parts (['include','singular','post']) or slash strings
     * ('include/singular/post'); returns deduped slash strings.
     *
     * @param array<mixed> $conditions
     * @return list<string>
     * @api pro
     */
    public static function normalize_conditions(array $conditions): array
    {
        $out = [];
        foreach ($conditions as $condition) {
            if (is_string($condition)) {
                $parts = explode('/', $condition);
            } elseif (is_array($condition)) {
                $parts = array_values($condition);
            } else {
                continue;
            }

            $parts = array_values(array_filter(array_map(
                static fn ($p): string => sanitize_text_field(is_scalar($p) ? (string) $p : ''),
                $parts
            ), static fn ($p) => '' !== $p));

            if ([] !== $parts) {
                $out[] = implode('/', $parts);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * A template's stored display conditions ([] when none).
     *
     * @return list<mixed>
     * @api pro
     */
    public static function conditions(int $id): array
    {
        $stored = get_post_meta($id, '_elementor_conditions', true);
        return is_array($stored) ? array_values($stored) : [];
    }

    /** @api pro */
    public static function normalize_type(string $type): string
    {
        $type = sanitize_key($type);
        return in_array($type, self::VALID_TYPES, true) ? $type : 'page';
    }

    /**
     * The template type a caller asked for: 'page' when none was given, the
     * type when Elementor's library knows it, else an error. An unknown type
     * is refused rather than turned into a page, so a template is never
     * silently made as something other than what was asked for.
     *
     * @return string|\WP_Error
     * @api pro
     */
    public static function resolve_type(string $type) // phpcs:ignore SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint -- signature pinned by tools/pro-api/pro-api.json
    {
        $type = sanitize_key($type);
        if ('' === $type) {
            return 'page';
        }
        if (in_array($type, self::VALID_TYPES, true)) {
            return $type;
        }

        return new \WP_Error(
            'invalid_template_type',
            sprintf('"%s" is not an Elementor template type. Use one of: %s.', $type, implode(', ', self::VALID_TYPES))
        );
    }

    /**
     * A template's element tree ([] when empty).
     *
     * @return array<mixed>
     * @api pro
     */
    public static function data(int $id): array
    {
        $raw = get_post_meta($id, '_elementor_data', true);
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = json_decode(is_string($raw) ? $raw : '', true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The status and password a template copied from $source must carry so
     * it is no easier to read than the source (issue #504).
     *
     * A template is published by default, and any edit_posts caller then
     * reads its element tree, so content copied out of a page keeps that
     * page's protection: its post_password is carried over, and a source
     * whose status is not public (private, draft, pending, future, ...)
     * yields a private template. A revision is judged by the post it
     * belongs to.
     *
     * @return array{post_status: string, post_password: string}
     * @api pro
     */
    public static function visibility_of(\WP_Post $source): array
    {
        if ('revision' === $source->post_type && $source->post_parent > 0) {
            $parent = get_post($source->post_parent);
            if ($parent instanceof \WP_Post) {
                $source = $parent;
            }
        }

        $status = get_post_status_object((string) get_post_status($source));
        $public = $status instanceof \stdClass && isset($status->public) && (bool) $status->public;

        return [
            'post_status'   => $public ? 'publish' : 'private',
            'post_password' => $source->post_password,
        ];
    }

    /**
     * Create a library template from an element tree.
     *
     * $visibility is visibility_of() for a template copied from an existing
     * post; a template built from caller-supplied elements leaves it empty
     * and is published without a password, as before. A caller without
     * publish_posts for the library gets a pending template (issue #940).
     *
     * $meta is extra post meta stored with the template, e.g. a loop item's
     * _elementor_source (wpmcp-pro#511).
     *
     * @param array<mixed>                                        $elements
     * @param array{post_status?: string, post_password?: string} $visibility
     * @param array<string, string>                              $meta
     * @return int|\WP_Error the new template post id.
     * @api pro
     */
    public static function create(string $title, string $type, array $elements, array $visibility = [], array $meta = []): int|\WP_Error
    {
        // A new template holds no containers yet: any container in it is new,
        // refused before the template post is created (wpmcp-pro#322).
        $refusal = Elementor_Page_Data::container_refusal([], $elements);
        if (null !== $refusal) {
            return $refusal;
        }

        $type  = self::normalize_type($type);
        $title = sanitize_text_field($title);

        $id = wp_insert_post(
            wp_slash([
                'post_title'    => '' !== $title ? $title : __('Untitled template', 'wpmcp'),
                'post_status'   => self::creation_status($visibility),
                'post_password' => $visibility['post_password'] ?? '',
                'post_type'     => self::POST_TYPE,
                'meta_input'  => array_merge($meta, [
                    '_elementor_edit_mode'     => 'builder',
                    '_elementor_template_type' => $type,
                ]),
            ]),
            true
        );

        if (is_wp_error($id)) {
            return $id;
        }

        if (taxonomy_exists('elementor_library_type')) {
            wp_set_object_terms($id, $type, 'elementor_library_type');
        }

        // The tree save can refuse (kses for this user, a corrupt tree) after
        // the post exists: delete the new post so a refused create leaves no
        // empty, possibly published template behind (issue #495).
        try {
            Elementor_Page_Data::save($id, $elements);
        } catch (\Throwable $e) {
            wp_delete_post($id, true);
            throw $e;
        }

        if (defined('ELEMENTOR_VERSION')) {
            update_post_meta($id, '_elementor_version', ELEMENTOR_VERSION);
        }

        return $id;
    }

    /**
     * The status a new template is created with (issue #940). A caller who
     * cannot publish elementor_library posts gets `pending`, as wp-admin
     * offers them only "Submit for review"; private needs the same capability
     * in core, so it falls back to pending too. Otherwise the requested
     * visibility: private when asked, publish by default.
     *
     * @param array{post_status?: string, post_password?: string} $visibility
     */
    private static function creation_status(array $visibility): string
    {
        $type = get_post_type_object(self::POST_TYPE);
        $cap  = $type instanceof \WP_Post_Type && is_string($type->cap->publish_posts) ? $type->cap->publish_posts : 'publish_posts';
        if (! current_user_can($cap)) {
            return 'pending';
        }
        return 'private' === ($visibility['post_status'] ?? '') ? 'private' : 'publish';
    }

    /**
     * Whether $elements is a well-formed element list: a plain list (0..n-1
     * integer keys) whose every entry is an array, recursively through each
     * entry's `elements` child list.
     *
     * Untrusted JSON reaches regenerate_ids() and create() straight off the
     * wire, and both walk the tree assuming arrays, so callers validate first
     * and return a WP_Error instead of letting a TypeError escape as a fatal.
     *
     * @param mixed $elements
     * @api pro
     */
    public static function is_element_list($elements): bool // phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint -- signature pinned by tools/pro-api/pro-api.json
    {
        if (! is_array($elements) || $elements !== array_values($elements)) {
            return false;
        }

        foreach ($elements as $element) {
            if (! is_array($element)) {
                return false;
            }
            if (isset($element['elements']) && ! self::is_element_list($element['elements'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recursively assign fresh 7-char Elementor ids to every element, avoiding
     * any id already present in $taken (so applied content never collides with
     * the target page). $taken is mutated as ids are claimed.
     *
     * @param array<mixed>       $elements
     * @param array<string,bool> $taken
     * @return array<mixed>
     * @api pro
     */
    public static function regenerate_ids(array $elements, array &$taken): array
    {
        return array_map(
            static function ($element) use (&$taken): array {
                if (! is_array($element)) {
                    throw new \TypeError('An Elementor element must be an array.');
                }
                do {
                    $id = Element_Id::generate();
                } while (isset($taken[$id]));
                $taken[$id] = true;

                $element['id'] = $id;

                if (isset($element['elements']) && is_array($element['elements']) && [] !== $element['elements']) {
                    $element['elements'] = self::regenerate_ids($element['elements'], $taken);
                }

                return $element;
            },
            $elements
        );
    }

    /**
     * Every element id in a tree, recursively.
     *
     * @param array<mixed> $elements
     * @return list<string>
     * @api pro
     */
    public static function collect_ids(array $elements): array
    {
        $ids = [];
        foreach ($elements as $element) {
            if (! is_array($element)) {
                $ids[] = '';
                continue;
            }
            $ids[] = is_scalar($element['id'] ?? null) ? (string) $element['id'] : '';
            if (isset($element['elements']) && is_array($element['elements']) && [] !== $element['elements']) {
                $ids = array_merge($ids, self::collect_ids($element['elements']));
            }
        }
        return $ids;
    }
}
