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
        // A request recorded for 2.0.x undo points (Rollback_Approval) says so.
        if (is_array($details['binding'] ?? null) && isset($details['binding']['legacy'])) {
            $details['conflict_detection']          = 'unavailable';
            $details['historical_conflict_checked'] = false;
            $details['warning']                     = implode(',', Rollback_Conflicts::warning_codes(is_array($details['binding']['legacy']) ? array_map(static fn (mixed $i): mixed => is_array($i) ? ($i['status'] ?? '') : '', $details['binding']['legacy']) : []));
        }
        if (is_string($details['via'] ?? null)) {
            $reason .= ' via=' . $details['via'];
        }
        if (is_string($details['recovery_session'] ?? null)) {
            $reason .= ' recovery_session=' . $details['recovery_session'];
        }
        if (is_string($details['conflict_detection'] ?? null)) {
            $reason .= ' conflict_detection=' . $details['conflict_detection'];
        }
        if (false === ($details['historical_conflict_checked'] ?? null)) {
            $reason .= ' historical_conflict_checked=false';
        }
        if (is_string($details['authorization'] ?? null)) {
            $reason .= ' authorization=' . $details['authorization'];
        }
        if (is_string($details['warning'] ?? null)) {
            $reason .= ' warning=' . $details['warning'];
        }
        if (is_string($details['verified'] ?? null)) {
            $reason .= ' verified=' . $details['verified'];
        }
        if (is_string($details['compensated'] ?? null)) {
            $reason .= ' compensated=' . $details['compensated'];
        }
        if (is_string($details['status'] ?? null)) {
            $reason .= ' status=' . $details['status'];
        }
        if (is_string($details['code'] ?? null)) {
            $reason .= ' code=' . $details['code'];
        }
        // Why an authorized force stopped before restoring anything; last,
        // as it is free text.
        if (is_string($details['failure'] ?? null)) {
            $reason .= ' failure=' . $details['failure'];
        }
        $reason .= ' user=' . get_current_user_id();
        Governance_Audit_Log::record_quietly('wpmcp/rollback-force', ! in_array($event, [ 'refused', 'denied', 'aborted' ], true), $reason);

        /**
         * Fires for every forced-rollback event: requested, approved,
         * denied, refused, forced, incomplete (an unverifiable restore that
         * did not read back as its undo point), force-failed.
         *
         * @param string               $event
         * @param array<string, mixed> $details
         */
        // The record's signature is signing material, never audit data
        // (wpmcp-pro#313): the approval id is the reference.
        unset($details['mac']);
        do_action('wpmcp_rollback_force_audited', $event, $details);
    }
}
