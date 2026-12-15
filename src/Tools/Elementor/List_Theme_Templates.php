<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * List Elementor theme-builder templates (header, footer, single, archive,
 * ...), optionally filtered to one template_type, with each one's display
 * conditions. types lists saved section, page and container templates and
 * popups too. conditions=true lists the display conditions Elementor Pro
 * registered instead (wpmcp-pro#761). Read-only.
 */
final class List_Theme_Templates
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        if (true === ($args['conditions'] ?? false)) {
            if (isset($args['template_type']) || isset($args['types'])) {
                return new \WP_Error('conflicting_args', 'conditions=true lists display conditions, not templates: leave out template_type and types.');
            }
            return self::conditions();
        }

        $filter = \WPMCP\Integrations\Typed::str($args['template_type'] ?? '');
        if ('' !== $filter && ! Elementor_Template_Data::is_theme_type($filter)) {
            return new \WP_Error(
                'invalid_theme_type',
                sprintf('"%s" is not a theme-builder location.', $filter)
            );
        }

        // Issue #853: types lists any library template type, saved sections,
        // pages, containers and popups included; the default stays theme types.
        $wanted = $args['types'] ?? null;
        if (null !== $wanted) {
            if ('' !== $filter) {
                return new \WP_Error('conflicting_args', 'Pass either template_type (one theme location) or types (any template types), not both.');
            }
            if (! is_array($wanted) || [] === $wanted) {
                return new \WP_Error('invalid_template_type', 'types must be a non-empty array of template types.');
            }
            $types = [];
            foreach ($wanted as $type) {
                $type = is_scalar($type) ? sanitize_key((string) $type) : '';
                if (! in_array($type, Elementor_Template_Data::VALID_TYPES, true)) {
                    return new \WP_Error(
                        'invalid_template_type',
                        sprintf('"%s" is not an Elementor template type. Known types: %s.', $type, implode(', ', Elementor_Template_Data::VALID_TYPES))
                    );
                }
                $types[] = $type;
            }
            $types = array_values(array_unique($types));
        } else {
            $types = '' !== $filter ? [sanitize_key($filter)] : Elementor_Template_Data::THEME_TYPES;
        }

        // Only the templates the caller may read (wpmcp-pro#560).
        $posts = \WPMCP\Tools\Content\Readable_Posts::get_posts([
            'post_type'      => Elementor_Template_Data::POST_TYPE,
            'post_status'    => ['publish', 'draft', 'private'],
            'posts_per_page' => 200,
            'orderby'        => 'title',
            'order'          => 'ASC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded admin read: at most 200 rows over Elementor's template CPT, an inherently small set.
            'meta_query'     => [
                [
                    'key'     => '_elementor_template_type',
                    'value'   => $types,
                    'compare' => 'IN',
                ],
            ],
        ]);

        $templates = [];
        foreach ($posts as $post) {
            if (! $post instanceof \WP_Post) {
                continue;
            }
            $templates[] = [
                'template_id'   => $post->ID,
                'title'         => get_the_title($post),
                'template_type' => \WPMCP\Integrations\Typed::str(get_post_meta($post->ID, '_elementor_template_type', true)),
                'conditions'    => Elementor_Template_Data::conditions($post->ID),
            ];
        }

        return ['templates' => $templates];
    }

    /**
     * The display conditions Elementor Pro's conditions manager registered,
     * so a caller can build a valid condition instead of guessing
     * (wpmcp-pro#761): each name with its label, its sub-conditions and, for
     * one that takes an id, what the id points at (post with its post types,
     * term with its taxonomy, or author). Refused without Elementor Pro,
     * which alone registers conditions.
     *
     * @return array<string,mixed>|\WP_Error
     */
    private static function conditions(): array|\WP_Error
    {
        $refusal = Elementor_Pro_Requirement::refusal('Display conditions');
        if (null !== $refusal) {
            return $refusal;
        }

        $config = Template_Conditions::config() ?? [];
        $out    = [];
        foreach ($config as $name => $entry) {
            $name  = (string) $name;
            $entry = is_array($entry) ? $entry : [];
            $row   = ['name' => $name];
            if (is_scalar($entry['label'] ?? null)) {
                $row['label'] = (string) $entry['label'];
            }
            $subs = [];
            foreach (is_array($entry['sub_conditions'] ?? null) ? $entry['sub_conditions'] : [] as $sub) {
                if (is_string($sub) && '' !== $sub) {
                    $subs[] = $sub;
                }
            }
            if ([] !== $subs) {
                $row['sub_conditions'] = $subs;
            }
            $target = Template_Conditions::id_target($name, $config);
            if (null !== $target) {
                $row['id'] = self::id_type($target);
            }
            $out[] = $row;
        }

        return [
            'format'     => 'include|exclude/<name>[/<sub_name>[/<id>]]',
            'conditions' => $out,
            'count'      => count($out),
        ];
    }

    /**
     * @param array{object:string,post_type:array<int,string>,taxonomy:string} $target
     * @return array<string,mixed>
     */
    private static function id_type(array $target): array
    {
        if ('tax' === $target['object']) {
            return '' !== $target['taxonomy'] ? ['type' => 'term', 'taxonomy' => $target['taxonomy']] : ['type' => 'term'];
        }
        if ('post' === $target['object'] && [] !== $target['post_type']) {
            return ['type' => 'post', 'post_type' => $target['post_type']];
        }
        if ('user' === $target['object'] || 'author' === $target['object']) {
            return ['type' => 'author'];
        }

        return ['type' => $target['object']];
    }
}
