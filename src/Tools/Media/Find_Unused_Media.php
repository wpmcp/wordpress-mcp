<?php

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * find-unused-media (issue #383): attachments that nothing on the site
 * references, so a Media Library clean-up does not mean opening every post by
 * hand. Read-only; deletion stays with delete-media, which backs files up.
 *
 * The costly mistake is a false "unused", because the agent then deletes an
 * image a page still shows. So every check errs toward "used": a reference is
 * matched loosely (an id in any JSON or serialized "...id" key, a URL by its
 * upload path stem so every size variant counts) and anything that looks like
 * one keeps the attachment off the list (the search itself is Media_Uses, which
 * the undo of an import asks too). What may be a use or something else (a
 * plain number in an unrelated setting, the file name under another address)
 * is listed apart, in "maybe_used", with the place. The locations checked are:
 *
 *  - featured_image:   _thumbnail_id on any post other than a revision.
 *  - site_logo_icon:   site_icon, the custom_logo theme mod, site_logo.
 *  - post_content_*:   post content of every post type but revisions, by URL
 *                      (plain and JSON-escaped) and by id (wp-image-N class,
 *                      block and JSON "id" attributes, gallery ids).
 *  - post_meta_*:      every post meta value but revisions' and attachment
 *                      bookkeeping, which is where page builders keep their
 *                      data (JSON with escaped slashes, or serialized arrays),
 *                      plus custom fields holding the bare id and product
 *                      gallery id lists.
 *  - post_excerpt:     the same in excerpts, which are WooCommerce's short descriptions.
 *  - term_meta:        term meta by URL, id and bare id (category thumbnails).
 *  - term_description, comments, user_meta, links, and order_meta in a shop.
 *  - options:          non-transient options by URL and by id (widgets, theme
 *                      mods such as the header image).
 *
 * A revision's content does not count: once the page itself dropped the image
 * nothing renders it.
 *
 * Large libraries are scanned in pages keyed by an attachment id cursor, and
 * each page also stops at a time budget (at least one attachment is always
 * scanned, so repeated calls always finish), so one call cannot time out.
 */
class Find_Unused_Media
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE     = 200;

    /** Attachments looked up in one pass over the tables. */
    private const SEARCHED_TOGETHER = 50;

    /** Seconds one call may spend scanning before it hands back a cursor. */
    public const TIME_BUDGET = 20.0;

    public const CHECKS = [
        'featured_image',
        'site_logo_icon',
        'post_content_id',
        'post_content_url',
        'post_meta_id',
        'post_meta_url',
        'post_excerpt',
        'term_meta',
        'term_description',
        'options',
        'comments',
        'user_meta',
        'links',
        'order_meta',
    ];

    private const NOT_CHECKED = 'Theme and plugin files, custom database tables, CSS files and other sites are not scanned. Review before deleting; delete-media backs files up for rollback.';

    public function handle(array $args): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $started  = microtime(true);
        $budget   = (float) apply_filters('wpmcp_find_unused_media_time_budget', self::TIME_BUDGET);
        $per_page = min(self::MAX_PER_PAGE, max(1, (int) ($args['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $cursor   = max(0, (int) ($args['cursor'] ?? 0));
        $with_un  = ! empty($args['unattached']);

        // "image" matches image/*, "image/png" exactly. The clause is one of
        // two literals so the query below is visibly prepared (issue #1147).
        $type      = trim((string) ($args['type'] ?? ''));
        $exact     = false !== strpos($type, '/');
        $mime_args = '' === $type ? [] : [ $exact ? $type : $wpdb->esc_like($type) . '/%' ];
        $mime_sql  = ('' === $type ? '' : ($exact ? ' AND post_mime_type = %s' : ' AND post_mime_type LIKE %s'));
        // Media on a post the caller may not read is not scanned or counted
        // (wpmcp-pro#555). The clause is built with $wpdb->prepare().
        $readable = \WPMCP\Tools\Content\Content_Guard::readable_posts_where([ 'attachment' ], $wpdb->posts);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- id-keyed paging over attachments; the mime clause is built from placeholders.
        $batch = (array) $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_mime_type, post_date, post_parent FROM %i WHERE post_type = 'attachment' AND post_status IN ('inherit', 'private') AND ID > %d{$mime_sql}", array_merge([ $wpdb->posts, $cursor ], $mime_args)) . $readable . $wpdb->prepare(' ORDER BY ID ASC LIMIT %d', $per_page));

        $uses     = new Media_Uses($wpdb);
        $mentions = [];

        $items         = [];
        $maybe         = [];
        $unattached    = [];
        $total_bytes   = 0;
        $scanned       = 0;
        $last_id       = $cursor;
        $stopped_early = false;

        foreach ($batch as $index => $row) {
            if ($index > 0 && (microtime(true) - $started) >= $budget) {
                $stopped_early = true;
                break;
            }
            if (0 === $index % self::SEARCHED_TOGETHER) {
                // One read of each table for these files together; the budget is checked between two.
                $mentions = $uses->mentions(array_map(static fn (mixed $next): int => is_numeric($next) ? (int) $next : 0, array_slice(array_column($batch, 'ID'), $index, self::SEARCHED_TOGETHER)));
            }

            $id      = (int) $row->ID;
            $last_id = $id;
            ++$scanned;

            $stems  = $uses->path_stems($id);
            $checks = $stems ? self::CHECKS : array_values(array_diff(self::CHECKS, [ 'post_content_url', 'post_meta_url' ]));
            $use    = $uses->first($id, [], $mentions);
            $used   = null !== $use && $use->sure;

            if ($with_un && 0 === (int) $row->post_parent) {
                $unattached[] = [
                    'media_id' => $id,
                    'title'    => (string) $row->post_title,
                    'url'      => (string) wp_get_attachment_url($id),
                    'used'     => $used,
                ];
            }

            if (null !== $use) {
                if (! $use->sure) {
                    $maybe[] = [
                        'media_id' => $id,
                        'title'    => get_the_title($id),
                        'url'      => (string) wp_get_attachment_url($id),
                        'seen_in'  => $use->place,
                    ];
                }
                continue;
            }

            $bytes        = $this->size_on_disk($id);
            $total_bytes += $bytes;
            $items[]      = [
                'media_id'    => $id,
                'title'       => (string) $row->post_title,
                'url'         => (string) wp_get_attachment_url($id),
                'mime_type'   => (string) $row->post_mime_type,
                'date'        => (string) $row->post_date,
                'post_parent' => (int) $row->post_parent,
                'size_bytes'  => $bytes,
                'checks'      => $checks,
            ];
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- attachment count for the paging envelope; the mime clause is built from placeholders.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE post_type = 'attachment' AND post_status IN ('inherit', 'private') AND ID > %d{$mime_sql}", array_merge([ $wpdb->posts, 0 ], $mime_args)) . $readable);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- attachments left after the cursor; the mime clause is built from placeholders.
        $remaining = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE post_type = 'attachment' AND post_status IN ('inherit', 'private') AND ID > %d{$mime_sql}", array_merge([ $wpdb->posts, $last_id ], $mime_args)) . $readable);

        $out = [
            'items'         => $items,
            'unused_count'  => count($items),
            'maybe_used'    => $maybe,
            'total_bytes'   => $total_bytes,
            'scanned'       => $scanned,
            'total'         => $total,
            'remaining'     => $remaining,
            'next_cursor'   => $remaining > 0 ? $last_id : null,
            'done'          => 0 === $remaining,
            'stopped_early' => $stopped_early,
            'per_page'      => $per_page,
            'checks'        => self::CHECKS,
            'not_checked'   => self::NOT_CHECKED,
        ];
        if ($with_un) {
            $out['unattached'] = $unattached;
        }

        return $out;
    }

    private function size_on_disk(int $id): int
    {
        $file = get_attached_file($id);
        if (! is_string($file) || '' === $file) {
            return 0;
        }

        $dir   = trailingslashit(dirname($file));
        $paths = [ $file ];
        $meta  = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            if (! empty($meta['original_image'])) {
                $paths[] = $dir . wp_basename((string) $meta['original_image']);
            }
            foreach ((array) ($meta['sizes'] ?? []) as $size) {
                if (is_array($size) && ! empty($size['file'])) {
                    $paths[] = $dir . wp_basename((string) $size['file']);
                }
            }
        }

        $bytes = 0;
        foreach (array_unique($paths) as $path) {
            if (is_file($path)) {
                $bytes += (int) filesize($path);
            }
        }

        return $bytes;
    }
}
