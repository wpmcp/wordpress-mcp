<?php

namespace WPMCP\Tools\Export;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Content\Content_Guard;
use WPMCP\Tools\Filesystem\Filesystem_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Import a WordPress eXtended RSS (WXR) file, creating posts via
 * wp_insert_post(). Content creation at scale is NOT trivially undoable
 * (unlike the rest of this plugin's mutations, there is no single
 * object_type/object_id for Safe_Mutation to snapshot: an import can create
 * an arbitrary number of new posts), so this tool is disabled by default
 * and requires an explicit opt-in plus confirm:true on every call. Every
 * created post id is returned so a caller can follow up with delete-post
 * for each one, but this is honestly reported as recoverable:false rather
 * than overclaiming an automatic rollback.
 *
 * Parses <item> elements with a lightweight reader (SimpleXMLElement) rather
 * than depending on the WordPress Importer plugin, which is not part of
 * WordPress core and cannot be assumed present.
 *
 * `file` is confined to the exports directory (issue #603): the directory
 * export-content writes to and list-exports lists, uploads/wpmcp-exports.
 * A bare name is taken relative to it. Absolute paths elsewhere, `../`, a
 * symlink that leaves the directory, stream wrappers and URLs are all
 * refused with one message that does not depend on whether the path exists,
 * so the tool cannot be used to probe or read the server's filesystem.
 */
class Import_Content
{
    /** The one refusal for any file outside the exports directory (issue #603). */
    public const OUTSIDE_MESSAGE = '"file" must be a WXR (.xml) file in the WPMCP exports directory (uploads/wpmcp-exports). Pass a name from list-exports or the path export-content returned.';

    private const VALID_STATUSES = ['draft', 'publish', 'pending', 'private', 'future'];

    public function __construct(private readonly Kses_Safety $kses = new Kses_Safety())
    {
    }

    /**
     * Disabled by default: sites must opt in with
     * add_filter('wpmcp_enable_import', '__return_true') before this tool
     * will run at all, in addition to the caller passing confirm:true.
     */
    public static function is_enabled(): bool
    {
        return (bool) apply_filters('wpmcp_enable_import', false);
    }

    public function handle(array $args): array
    {
        // Restoring a page from its mirror file (issue #298) is a single
        // snapshotted write that rollback-operation undoes, so neither the
        // bulk-import opt-in nor confirm applies to it.
        if (! empty($args['mirror'])) {
            return (new Content_Mirror())->restore($args);
        }

        if (! self::is_enabled()) {
            throw new \WPMCP\MCP\Opt_In_Required('The import-content tool is disabled.', 'wpmcp_enable_import');
        }
        if (true !== ($args['confirm'] ?? null)) {
            throw \WPMCP\MCP\Confirmation_Required::in_arguments('Importing content creates posts that are not automatically reversible. Pass confirm:true to proceed.');
        }

        $file = self::resolve_import_file((string) ($args['file'] ?? ''));

        $items = $this->parse_items($file);

        // What kses will remove from each item is reported (#1243).
        $removed = [];
        foreach ($items as $item) {
            $removed = array_merge($removed, $this->kses->sanitization(0, $item['content'])['removed'] ?? []);
        }
        $sanitized = [] === $removed ? [] : ['sanitized' => true, 'removed' => array_values(array_unique($removed))];

        $created_post_ids = [];
        $as_draft         = [];
        $meta_refused     = [];
        foreach ($items as $item) {
            $post_type = $item['post_type'] ?? 'post';
            if (! Content_Guard::is_writable_post_type($post_type)) {
                continue;
            }
            $status = in_array($item['status'], self::VALID_STATUSES, true) ? $item['status'] : 'draft';
            // The file carries no date, and WordPress publishes a scheduled post without one at once.
            $scheduled = 'future' === $status;
            $status    = $scheduled ? 'draft' : $status;

            $post_id = wp_insert_post(wp_slash([
                'post_type'    => $post_type,
                'post_status'  => $status,
                'post_title'   => $item['title'],
                'post_content' => $item['content'],
            ]), true);
            if (is_wp_error($post_id)) {
                continue;
            }
            $post_id = (int) $post_id;

            foreach ($item['meta'] as $key => $value) {
                $why = $this->meta_refusal($key, $value);
                if (null !== $why) {
                    // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a field of the tool's meta_refused result, not a query argument.
                    $meta_refused[] = [ 'post_id' => $post_id, 'meta_key' => $key, 'reason' => $why ];
                    continue;
                }
                update_post_meta($post_id, $key, wp_slash($value));
            }

            $created_post_ids[] = $post_id;
            if ($scheduled) {
                $as_draft[] = $post_id;
            }
        }

        return [
            'imported_count'    => count($created_post_ids),
            'created_post_ids'  => $created_post_ids,
            'recoverable'       => false,
            'note'              => 'Content creation is not automatically reversible. Use delete-post with each id in created_post_ids to undo.',
        ] + ([] === $as_draft ? [] : [ 'scheduled_as_draft' => $as_draft ]) + $sanitized + ([] === $meta_refused ? [] : [ 'meta_refused' => $meta_refused ]);
    }

    /**
     * Why a WXR meta row is not imported, or null: the checks set-post-meta
     * applies (wpmcp-pro#490). A protected key is refused for everyone; for a
     * user without unfiltered_html also a page builder's row, a value kses
     * would change and a value holding serialized data.
     */
    private function meta_refusal(string $key, string $value): ?string
    {
        if (true !== Content_Guard::check_meta([ $key => $value ])) {
            return 'protected meta key';
        }
        if (current_user_can('unfiltered_html')) {
            return null;
        }
        if ((new Builder_Meta_Keys())->owns($key)) {
            return 'page builder key, needs unfiltered_html';
        }
        if (null !== $this->kses->values_refusal('', $value, 'meta value') || null !== $this->kses->serialized_refusal('', $value, 'meta value')) {
            return 'value needs unfiltered_html';
        }
        return null;
    }

    /**
     * Confine an import path to the exports directory (issue #603) and
     * return its canonical path. Every way out is refused with
     * OUTSIDE_MESSAGE, decided before the path is checked for existence
     * outside the directory, so the answer never says whether such a path
     * exists. Only a missing file inside the directory gets its own message.
     */
    public static function resolve_import_file(string $file): string
    {
        $refuse = static function (): void {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed plugin literal with no interpolated operand, returned as a JSON error, never rendered.
            throw new \InvalidArgumentException(self::OUTSIDE_MESSAGE);
        };

        // Any scheme (php://, file://, phar://, data:, http://, glob://...)
        // is refused outright; Filesystem_Guard would treat it as a relative
        // name, but there is no reason to let a wrapper anywhere near it.
        if ('' === $file || 1 === preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $file) || false !== strpos($file, '://')) {
            $refuse();
        }
        if ('xml' !== strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            $refuse();
        }

        $dir = Export_Dir::path();
        if (! is_dir($dir)) {
            $refuse();
        }

        // resolve_path() canonicalises `../` and symlinks (including a
        // symlinked leaf) and refuses anything that lands outside $dir.
        $resolved = Filesystem_Guard::resolve_path($file, $dir);
        if (is_wp_error($resolved)) {
            $refuse();
        }
        $dir_real = (string) realpath($dir);
        if ('' === $dir_real || 0 !== strpos($resolved, rtrim($dir_real, '/\\') . DIRECTORY_SEPARATOR)) {
            $refuse();
        }
        if ('xml' !== strtolower(pathinfo($resolved, PATHINFO_EXTENSION))) {
            $refuse();
        }

        if (! is_file($resolved)) {
            throw new \InvalidArgumentException('"file" must be a path to an existing WXR file.');
        }

        return $resolved;
    }

    /** @return array<int, array{title: string, content: string, status: string, post_type: string, meta: array<string, string>}> */
    private function parse_items(string $file): array
    {
        $previous = libxml_use_internal_errors(true);
        $xml      = simplexml_load_file($file, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($previous);

        if (false === $xml) {
            throw new \InvalidArgumentException('"file" is not valid XML.');
        }

        $wp_ns = 'http://wordpress.org/export/1.2/';

        $items = [];
        foreach ($xml->channel->item ?? [] as $item) {
            $wp = $item->children($wp_ns);
            $content_ns = $item->children('http://purl.org/rss/1.0/modules/content/');

            $meta = [];
            foreach ($wp->postmeta ?? [] as $postmeta) {
                $meta_ns = $postmeta->children($wp_ns);
                $key     = (string) $meta_ns->meta_key;
                if ('' === $key) {
                    continue;
                }
                $meta[$key] = (string) $meta_ns->meta_value;
            }

            $items[] = [
                'title'     => (string) $item->title,
                'content'   => (string) $content_ns->encoded,
                'status'    => (string) $wp->status,
                'post_type' => '' !== (string) $wp->post_type ? (string) $wp->post_type : 'post',
                'meta'      => $meta,
            ];
        }

        return $items;
    }
}
