<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

use WPMCP\Tools\Media\Media_Uses;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Deletes the files an undone import added to the Media Library, unless the
 * site uses them elsewhere by now (wpmcp-pro#1186). Deleting an attachment
 * is final, so a file whose uses could not all be searched stays too.
 *
 * One instance serves one undo: the time limit is for all its files
 * together, so the undo of many imports on a large site still ends. The
 * files it did not get to stay.
 *
 * @phpstan-import-type Mentions from Media_Uses
 */
final class Imported_Media
{
    /** Seconds one undo may spend searching for uses (filter wpmcp_undo_media_search_seconds). */
    public const SEARCH_SECONDS = 10.0;

    private readonly Media_Uses $uses;

    /** @var array<int, true> The files the rows in $mentions were searched for. */
    private array $searched = [];

    /** @var Mentions|null Null when that search did not finish. */
    private ?array $mentions = null;

    public function __construct(\wpdb $db)
    {
        $seconds    = apply_filters('wpmcp_undo_media_search_seconds', self::SEARCH_SECONDS);
        $this->uses = new Media_Uses($db, microtime(true) + (is_numeric($seconds) ? (float) $seconds : self::SEARCH_SECONDS));
    }

    public static function for_site(): self
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            throw new \RuntimeException('wpdb is not loaded.');
        }

        return new self($db);
    }

    /**
     * Search once for all the files about to be deleted, which takes hardly
     * longer than for one. Posts may be taken away between this and
     * delete(), but not changed otherwise.
     *
     * @param list<int> $media_ids
     */
    public function search(array $media_ids): void
    {
        if ([] === $media_ids || [] === array_diff($media_ids, array_keys($this->searched))) {
            return;
        }
        $this->searched = array_fill_keys($media_ids, true);
        try {
            $this->mentions = $this->uses->mentions($media_ids);
        } catch (\RuntimeException $e) {
            unset($e);
            $this->mentions = null;
        }
    }

    /**
     * Delete the attachment and its files.
     *
     * @param list<int> $undone Posts this undo takes away, whose uses do not count.
     * @return string|null Why it was left in the Media Library, or null when it is gone.
     */
    public function delete(int $media_id, array $undone): ?string
    {
        $this->search([ $media_id ]);
        try {
            $use = null === $this->mentions ? false : $this->uses->first($media_id, $undone, $this->mentions);
        } catch (\RuntimeException $e) {
            unset($e);
            $use = false;
        }
        if (false === $use) {
            return sprintf('Media file %d was kept: the search for other places that use it did not finish, and deleting it is final. If nothing uses it, delete it in the Media Library.', $media_id);
        }
        if (null !== $use) {
            return sprintf($use->sure ? 'Media file %d was kept, because it is used elsewhere now: %s.' : 'Media file %d was kept, because it may be used elsewhere: its number or file name is in %s. If that is something else, delete the file in the Media Library.', $media_id, $use->place);
        }

        return wp_delete_attachment($media_id, true) instanceof \WP_Post ? null : sprintf('Media file %d could not be deleted; it was left in the Media Library.', $media_id);
    }
}
