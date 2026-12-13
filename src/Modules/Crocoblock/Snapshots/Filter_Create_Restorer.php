<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Snapshots;

use WPMCP\Api\V1\Attribute\Snapshot_Type;
use WPMCP\Api\V1\Contract\Snapshot_Restorer;
use WPMCP\Modules\Crocoblock\Adapter\Filter_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The undo point of a JetSmartFilters filter create (wpmcp-pro#377). A new
 * filter's post id is not known before it is saved, so the create names a
 * token instead: the snapshot is taken under that token before the write,
 * the filter is saved carrying it (Filter_Store::CREATE_TOKEN_META), and
 * undoing finds the filters that carry it and moves them to the trash
 * through JetSmartFilters' own Move to Trash. Nothing is deleted, so the
 * undo can itself be undone with restore-post.
 *
 * A create whose write never happened leaves no filter with its token, and
 * its undo has nothing to do. A filter someone has since unpublished is not
 * moved (JetSmartFilters' trash moves published filters only), and the undo
 * says so instead of claiming it.
 */
#[Snapshot_Type(type: self::TYPE, capability: 'manage_options')]
final class Filter_Create_Restorer implements Snapshot_Restorer
{
    public const TYPE = 'crocoblock/jsf_filter_create';

    public function __construct(private readonly Filter_Store $store)
    {
    }

    /**
     * @param array<string, mixed> $target
     * @return array<string, mixed>
     */
    public function capture(array $target): array
    {
        $token = $target['object_id'] ?? null;
        return [ 'token' => is_string($token) ? $token : '', 'post_type' => Filter_Store::POST_TYPE ];
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(array $snapshot): bool|\WP_Error
    {
        $data  = is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
        $token = is_string($data['token'] ?? null) ? $data['token'] : '';
        if ('' === $token) {
            return new \WP_Error('wpmcp_bad_snapshot', 'This filter create snapshot names no token, so there is nothing it can find to undo.');
        }
        if (! $this->store->present()) {
            return new \WP_Error('jetsmartfilters_inactive', 'JetSmartFilters is not active, so the filter this create made cannot be moved to the trash.');
        }
        foreach ($this->store->created_with($token) as $id) {
            $status = $this->store->status($id);
            if ('trash' === $status) {
                continue;
            }
            if ('publish' !== $status) {
                return new \WP_Error('not_published', sprintf('Filter %1$d is %2$s now, and JetSmartFilters moves only published filters to the trash; publish or trash it in JetSmartFilters, then undo again.', $id, $status));
            }
            if (! $this->store->trash($id)) {
                return new \WP_Error('trash_failed', sprintf('JetSmartFilters did not move filter %d to the trash.', $id));
            }
        }
        return true;
    }
}
