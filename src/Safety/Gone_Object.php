<?php

declare(strict_types=1);

// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Safety).

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether the object an undo would put back is gone, so that restoring its
 * snapshot changes nothing (wordpress-mcp#1928). Rollback_Service refuses
 * such an undo before it claims the undo point, and does not record one it
 * reached without that check: recorded as undone, it blocked the undo of
 * the later delete, which was the only way to get the object back.
 *
 * Each type answers by reading only. The undo of the delete itself is never
 * refused here: its snapshot says that write removed the object.
 */
final class Gone_Object
{
    /**
     * Why restoring $snapshot would change nothing, or null.
     *
     * @param array<array-key, mixed> $snapshot
     */
    public static function reason(array $snapshot): ?string
    {
        return match ($snapshot['object_type'] ?? '') {
            FunnelKit_Funnel_Snapshot::TYPE      => FunnelKit_Funnel_Snapshot::gone($snapshot),
            FunnelKit_Automations_Snapshot::TYPE => FunnelKit_Automations_Snapshot::gone($snapshot),
            Helpdesk_Ticket_Snapshot::TYPE       => Helpdesk_Ticket_Snapshot::gone($snapshot),
            SureCart_Snapshot::TYPE              => SureCart_Snapshot::gone($snapshot),
            default                              => null,
        };
    }
}
