<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * List the Elementor global CSS classes of the active kit, in stored order
 * (empty when the feature has not been used).
 *
 * Reads through Global_Classes_Store, so it reports the same set the write
 * tools operate on across Elementor's 4.2 storage change (classes moved from
 * the kit's `_elementor_global_classes` meta into their own post type), with
 * the legacy kit meta still read as a fallback. The returned `state_hash` is
 * the optimistic lock every global class write requires as expected_hash.
 * Read-only. Refuses, as the write tools do, where Elementor cannot use
 * global classes (Elementor 3.x, or atomic elements off).
 *
 * `usage: true` adds to each class the posts that apply it
 * (Global_Class_Usage: exact total, first USAGE_POSTS listed). Still read only.
 */
final class List_Global_Classes
{
    /** Posts listed per class when usage is on; the total stays exact. */
    public const USAGE_POSTS = 5;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        // Elementor 3.x and atomic-off sites have no global classes to list
        // (issue #267): refuse as the write tools do, before asking
        // Elementor's repository for anything.
        if (! Global_Classes_Store::is_supported()) {
            return new \WP_Error('unsupported', Atomic_Support::unavailable_reason('Global classes'));
        }

        $state = Global_Classes_Store::read();
        if (is_wp_error($state)) {
            return $state;
        }

        $usage   = true === ($args['usage'] ?? false);
        $classes = [];
        foreach ($state['order'] as $id) {
            $class = $state['items'][$id];
            if ($usage) {
                $class['usage'] = Global_Class_Usage::scan($id, self::USAGE_POSTS);
            }
            $classes[] = $class;
        }

        return [
            'kit_id'     => $state['kit_id'],
            'classes'    => $classes,
            'order'      => $state['order'],
            'state_hash' => Global_Classes_Store::state_hash($state['items'], $state['order']),
        ];
    }
}
