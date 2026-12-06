<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A write failed its verify step, and automatic recovery did not restore the
 * snapshot because the object changed again after the write (wpmcp-pro#225):
 * restoring would have overwritten that later change. The undo point is kept,
 * with the state the failed write left as its after_hash, so a later
 * rollback-operation is conflict-checked against it.
 */
final class Recovery_Conflict extends Mutation_Failed
{
    private string $operation_id;

    public function __construct(string $operation_id)
    {
        parent::__construct(esc_html(sprintf(
            'Verification failed, and the object was changed again by another writer after this write, so it was not rolled back automatically: restoring the snapshot would overwrite that later change. Its undo point %s is kept; preview it with rollback-operation and decide.',
            $operation_id
        )));
        $this->operation_id = $operation_id;
    }

    public function operation_id(): string
    {
        return $this->operation_id;
    }
}
