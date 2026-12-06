<?php

declare(strict_types=1);

namespace WPMCP\Safety;

use WPMCP\Governance\Governance_Audit_Log;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The audit trail of forced rollbacks (wpmcp-pro#225): every request,
 * approval, denial, refusal and forced restore goes to the governance audit
 * log (wpmcp/rollback-force rows) and fires wpmcp_rollback_force_audited for
 * external logs. Auditing never blocks the outcome it records.
 */
final class Rollback_Audit
{
    /** @param array<string, mixed> $details */
    public static function record(string $event, array $details): void
    {
        $action = is_string($details['action'] ?? null) ? $details['action'] : '';
        $target = is_string($details['target'] ?? null) ? $details['target'] : '';
        $id     = is_string($details['id'] ?? null) ? $details['id'] : '';
        $reason = sprintf('force-%s %s %s approval=%s', $event, $action, $target, $id);
        if (is_string($details['via'] ?? null)) {
            $reason .= ' via=' . $details['via'];
        }
        if (is_string($details['recovery_session'] ?? null)) {
            $reason .= ' recovery_session=' . $details['recovery_session'];
        }
        if (is_string($details['code'] ?? null)) {
            $reason .= ' code=' . $details['code'];
        }
        Governance_Audit_Log::record_quietly('wpmcp/rollback-force', ! in_array($event, [ 'refused', 'denied' ], true), $reason);

        /**
         * Fires for every forced-rollback event: requested, approved,
         * denied, refused, forced.
         *
         * @param string               $event
         * @param array<string, mixed> $details
         */
        do_action('wpmcp_rollback_force_audited', $event, $details);
    }
}
