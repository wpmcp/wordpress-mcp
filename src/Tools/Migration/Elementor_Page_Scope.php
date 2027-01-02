<?php

declare(strict_types=1);

namespace WPMCP\Tools\Migration;

use WPMCP\Safety\Snapshot_Store;

if (! defined('ABSPATH')) {
    exit;
}

/** The Elementor pages one find-replace-content call may look at. */
final class Elementor_Page_Scope
{
    /**
     * @param array<int, string> $post_types
     * @param array<int, string> $statuses
     * @param array<int, int>    $post_ids Empty for every page.
     * @param string|null        $session  The session the call joins, when it named one.
     */
    public function __construct(
        private readonly array $post_types,
        private readonly array $statuses,
        private readonly array $post_ids,
        public readonly ?string $session
    ) {
    }

    /**
     * Ids of the pages built with Elementor, lowest first.
     *
     * @param list<int>|null $only Only these ids.
     * @return list<int>
     */
    public function ids(?array $only = null): array
    {
        $ids = null === $only ? $this->post_ids : ([] === $this->post_ids ? $only : array_intersect($this->post_ids, $only));
        if (null !== $only && [] === $ids) {
            return [];
        }
        $found = get_posts([
            'post_type'        => $this->post_types,
            'post_status'      => $this->statuses,
            'post__in'         => array_values($ids),
            'posts_per_page'   => -1,
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'fields'           => 'ids',
            'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- a site-wide pass must see every language and every page.
            'meta_key'         => '_elementor_edit_mode', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the one flag that says a page is built with Elementor.
            'meta_value'       => 'builder', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
        ]);

        return array_values(array_unique(array_filter($found, 'is_int')));
    }

    /**
     * Pages the same replacement already changed in the joined session, so a
     * repeated call carries on instead of changing them twice.
     *
     * @return list<int>
     */
    public function done(string $args_hash): array
    {
        if (null === $this->session) {
            return [];
        }
        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads this plugin's own live ledger.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT object_id FROM %i WHERE session_id = %s AND tool_name = 'find-replace-content' AND object_type = 'post' AND args_hash = %s AND rolled_back_at IS NULL AND after_hash IS NOT NULL",
            Snapshot_Store::table_name(),
            $this->session,
            $args_hash
        ));

        return array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids);
    }
}
