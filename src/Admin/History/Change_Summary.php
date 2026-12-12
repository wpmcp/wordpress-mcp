<?php

declare(strict_types=1);

namespace WPMCP\Admin\History;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Plain-language account of one recorded change for the Agent History
 * screen: what the agent did (the action), to what (the target) and which
 * parts changed (the details).
 *
 * The details come from the snapshots WPMCP already stores. Each operation's
 * snapshot is the item as it was BEFORE that change; the state AFTER it is
 * the next newer operation's snapshot of the same item, or the live item when
 * no newer change exists. Comparing the two names the fields that changed
 * without storing anything new.
 *
 * Pure apart from the WordPress lookups for titles and labels, so the
 * comparison is unit-testable with plain arrays.
 */
final class Change_Summary
{
    /** Post fields worth naming, with their label. */
    private const POST_FIELDS = [
        'post_title'   => 'Title',
        'post_status'  => 'Status',
        'post_content' => 'Content',
        'post_excerpt' => 'Excerpt',
        'post_name'    => 'Slug',
        'post_parent'  => 'Parent',
        'menu_order'   => 'Order',
        'post_date'    => 'Publish date',
    ];

    /** Custom fields that mean something to a site owner, with their label. */
    private const META_LABELS = [
        'mfn-page-items'         => 'BeBuilder layout',
        'mfn-page-items-seo'     => 'BeBuilder layout',
        'mfn-page-local-style'   => 'BeBuilder layout',
        '_elementor_css'         => 'Elementor layout',
        '_elementor_page_assets' => 'Elementor layout',
        '_elementor_element_cache' => 'Elementor layout',
        '_elementor_data'        => 'Elementor layout',
        '_bricks_page_content_2' => 'Bricks layout',
        '_fl_builder_data'       => 'Beaver Builder layout',
        '_breakdance_data'       => 'Breakdance layout',
        'ct_builder_json'        => 'Oxygen layout',
        'panels_data'            => 'SiteOrigin layout',
        'tve_updated_post'       => 'Thrive layout',
        '_wp_page_template'      => 'Page template',
        '_thumbnail_id'          => 'Featured image',
        '_yoast_wpseo_title'     => 'SEO title',
        '_yoast_wpseo_metadesc'  => 'SEO description',
        'rank_math_title'        => 'SEO title',
        'rank_math_description'  => 'SEO description',
        '_aioseo_title'          => 'SEO title',
        '_aioseo_description'    => 'SEO description',
    ];

    /** Bookkeeping fields WordPress rewrites on every save: never a change worth naming. */
    private const META_NOISE = [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme' ];

    /** Settings a site owner knows by another name. */
    private const OPTION_LABELS = [
        'blogname'        => 'Site title',
        'blogdescription' => 'Tagline',
        'page_on_front'   => 'Homepage',
        'page_for_posts'  => 'Posts page',
        'show_on_front'   => 'Homepage displays',
        'posts_per_page'  => 'Posts per page',
        'permalink_structure' => 'Permalinks',
        'sidebars_widgets' => 'Widgets',
    ];

    /** Verbs for the first word of a tool name. */
    private const VERBS = [
        'create'     => 'Created',
        'add'        => 'Added',
        'update'     => 'Updated',
        'edit'       => 'Edited',
        'set'        => 'Set',
        'delete'     => 'Deleted',
        'remove'     => 'Removed',
        'trash'      => 'Trashed',
        'restore'    => 'Restored',
        'assign'     => 'Assigned',
        'replace'    => 'Replaced',
        'install'    => 'Installed',
        'activate'   => 'Activated',
        'deactivate' => 'Deactivated',
        'switch'     => 'Switched',
        'upload'     => 'Uploaded',
        'import'     => 'Imported',
        'publish'    => 'Published',
        'move'       => 'Moved',
        'duplicate'  => 'Duplicated',
        'rename'     => 'Renamed',
        'reorder'    => 'Reordered',
        'bulk'       => 'Bulk',
    ];

    /** Whole-name actions that read better than the verb rule. */
    private const ACTIONS = [
        'update-builder-content' => 'Edited the page layout',
        'update-post'            => 'Edited',
        'create-post'            => 'Created',
        'delete-post'            => 'Deleted',
        'update-option'          => 'Changed a setting',
        'create-menu'            => 'Created a menu',
        'add-menu-item'          => 'Added a menu item',
        'assign-menu-to-location' => 'Placed a menu',
    ];

    /** The action, e.g. "Edited the page layout", from the tool name. */
    public static function action(string $tool_name): string
    {
        $tool = self::short_tool($tool_name);
        if (isset(self::ACTIONS[ $tool ])) {
            return self::t(self::ACTIONS[ $tool ]);
        }

        $words = array_values(array_filter(explode('-', $tool), static fn (string $w): bool => '' !== $w));
        if ([] === $words) {
            return self::t('Changed');
        }

        $first = strtolower($words[0]);
        if (isset(self::VERBS[ $first ])) {
            $words[0] = self::t(self::VERBS[ $first ]);
            $rest     = array_slice($words, 1);

            return trim($words[0] . ' ' . implode(' ', $rest));
        }

        return ucfirst(implode(' ', $words));
    }

    /** "update-builder-content" from "wpmcp/update-builder-content". */
    public static function short_tool(string $tool_name): string
    {
        $slash = strrpos($tool_name, '/');

        return false === $slash ? $tool_name : substr($tool_name, $slash + 1);
    }

    /**
     * The parts that changed between two snapshots of the same item, as
     * short sentences. Empty when nothing nameable changed or a side is
     * unknown.
     *
     * @param array<string, mixed>|null $before Snapshot before the change.
     * @param array<string, mixed>|null $after  Snapshot after it.
     * @return list<string>
     */
    public static function details(?array $before, ?array $after): array
    {
        if (null === $before) {
            return [];
        }

        $type = is_string($before['object_type'] ?? null) ? $before['object_type'] : '';

        switch ($type) {
            case 'post':
                return self::post_details(self::data($before), null === $after ? null : self::data($after));
            case 'option':
                return self::option_details(self::data($before), null === $after ? null : self::data($after));
        }

        return [];
    }

    /**
     * @param array<string, mixed>      $before
     * @param array<string, mixed>|null $after
     * @return list<string>
     */
    private static function post_details(array $before, ?array $after): array
    {
        $old = is_array($before['post'] ?? null) ? $before['post'] : null;
        if (null === $after) {
            return [];
        }
        $new = is_array($after['post'] ?? null) ? $after['post'] : null;

        if (null !== $old && null === $new) {
            return [ self::t('Deleted permanently') ];
        }
        if (null === $old && null !== $new) {
            return [ self::t('Brought back') ];
        }
        if (null === $old || null === $new) {
            return [];
        }

        $out = [];
        foreach (self::POST_FIELDS as $field => $label) {
            $a = self::scalar($old[ $field ] ?? '');
            $b = self::scalar($new[ $field ] ?? '');
            if ($a === $b) {
                continue;
            }
            $out[] = self::field_line(self::t($label), $field, $a, $b);
        }

        $meta_before = is_array($before['meta'] ?? null) ? $before['meta'] : [];
        $meta_after  = is_array($after['meta'] ?? null) ? $after['meta'] : [];
        $named       = [];
        $other       = [];
        foreach (array_unique(array_merge(array_keys($meta_before), array_keys($meta_after))) as $key) {
            $key = (string) $key;
            if (in_array($key, self::META_NOISE, true) || str_starts_with($key, '_wp_trash_')) {
                continue;
            }
            if (self::norm($meta_before[ $key ] ?? null) === self::norm($meta_after[ $key ] ?? null)) {
                continue;
            }
            if (isset(self::META_LABELS[ $key ])) {
                $named[ self::META_LABELS[ $key ] ] = true;
            } else {
                $other[] = $key;
            }
        }
        foreach (array_keys($named) as $label) {
            /* translators: %s: name of a part of the page, e.g. "BeBuilder layout". */
            $out[] = sprintf(self::t('%s changed'), self::t($label));
        }
        if ([] !== $other) {
            $shown = array_slice($other, 0, 3);
            $more  = count($other) - count($shown);
            $list  = implode(', ', $shown) . ($more > 0 ? ' ' . sprintf(self::t('and %d more'), $more) : '');
            /* translators: %s: custom field names. */
            $out[] = sprintf(_n('Custom field changed: %s', 'Custom fields changed: %s', count($other), 'wpmcp'), $list);
        }

        if (self::norm($before['terms'] ?? null) !== self::norm($after['terms'] ?? null)) {
            $out[] = self::t('Categories or tags changed');
        }

        return $out;
    }

    /**
     * @param array<string, mixed>      $before
     * @param array<string, mixed>|null $after
     * @return list<string>
     */
    private static function option_details(array $before, ?array $after): array
    {
        if (null === $after) {
            return [];
        }
        $a = $before['value'] ?? null;
        $b = $after['value'] ?? null;
        if (self::norm($a) === self::norm($b)) {
            return [];
        }
        if ((is_scalar($a) || null === $a) && (is_scalar($b) || null === $b)) {
            $name = is_string($before['name'] ?? null) ? $before['name'] : '';
            return [ self::value_line($name, self::scalar($a), self::scalar($b)) ];
        }

        return [ self::t('Several values changed') ];
    }

    private static function field_line(string $label, string $field, string $a, string $b): string
    {
        if ('post_content' === $field) {
            return self::t('Content changed');
        }
        if ('post_status' === $field) {
            $a = self::status_label($a);
            $b = self::status_label($b);
        }

        /* translators: 1: field name, 2: old value, 3: new value. */
        return sprintf(self::t('%1$s: %2$s → %3$s'), $label, self::quote($a), self::quote($b));
    }

    private static function value_line(string $name, string $a, string $b): string
    {
        if (in_array($name, [ 'page_on_front', 'page_for_posts' ], true)) {
            $a = self::page_name($a);
            $b = self::page_name($b);
        }

        /* translators: 1: old value, 2: new value. */
        return sprintf(self::t('%1$s → %2$s'), self::quote($a), self::quote($b));
    }

    /** The label for a setting name, e.g. "Homepage" for page_on_front. */
    public static function option_label(string $name): string
    {
        if (isset(self::OPTION_LABELS[ $name ])) {
            return self::t(self::OPTION_LABELS[ $name ]);
        }
        if (str_starts_with($name, 'theme_mods_')) {
            return self::t('Theme settings and menu locations');
        }

        return $name;
    }

    private static function page_name(string $id): string
    {
        $post = ctype_digit($id) && (int) $id > 0 ? get_post((int) $id) : null;

        return $post instanceof \WP_Post ? wp_strip_all_tags(get_the_title($post)) : ('0' === $id || '' === $id ? self::t('none') : $id);
    }

    private static function status_label(string $status): string
    {
        $object = get_post_status_object($status);

        return null !== $object && is_string($object->label) ? $object->label : $status;
    }

    private static function quote(string $value): string
    {
        if ('' === $value) {
            return self::t('empty');
        }
        $value = wp_strip_all_tags($value);
        if (mb_strlen($value) > 48) {
            $value = rtrim(mb_substr($value, 0, 47)) . '…';
        }

        return '“' . $value . '”';
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function data(array $snapshot): array
    {
        $data = $snapshot['data'] ?? null;

        return is_array($data) ? $data : [];
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** A stable string for comparing nested values. */
    private static function norm(mixed $value): string
    {
        $json = wp_json_encode($value);

        return false === $json ? '' : $json;
    }

    /**
     * Translated text for one of this class's literal strings. The literals
     * are listed in the constants above, so the call is not a literal for
     * the extractor; each literal is also a plain msgid in the wpmcp domain.
     */
    private static function t(string $text): string
    {
        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- the literals are the constants of this class.
        return __($text, 'wpmcp');
    }
}
