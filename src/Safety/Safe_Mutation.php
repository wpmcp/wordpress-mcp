<?php

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/** @api pro */
class Safe_Mutation
{
    /**
     * $context accepts two additive, optional keys beyond the ones already
     * documented at call sites:
     *  - 'operation_id': lets a caller that must act on the operation_id
     *    BEFORE the mutation runs (e.g. Delete_Media backing up files
     *    before the unlink that Safe_Mutation triggers) supply its own
     *    pre-generated UUID instead of the one this method would otherwise
     *    generate internally.
     *  - 'extra_snapshot_data': an array merged additively into the
     *    captured snapshot's 'data' key before it is persisted, for a
     *    caller that needs to attach extra recovery info (e.g. a file
     *    backup manifest) alongside the normal object snapshot.
     * Neither key is set by any existing caller, so omitting them is
     * byte-for-byte identical to the previous behavior.
     *
     * Two more optional keys, for the ledger (issues #723 and #728):
     *  - 'object_ref': what the Audit Log and list-operations name as the
     *    changed object when object_id does not say it (a plugin file for an
     *    'active_plugins' write, a file path, a cron hook). Without it a
     *    string object_id is the label (Snapshot_Store::object_ref()).
     *  - 'state_probe': a callable returning a comparable picture of the
     *    state the write changes (e.g. the active plugin lists). It is read
     *    once after the snapshot is saved; when the write then fails (it
     *    throws, its verify step fails, or the request dies mid-write) and
     *    the probe reads the same as before, nothing changed, so the undo
     *    point is voided instead of being left in the ledger as a mutation
     *    that never happened. A failure that did change the probed state
     *    keeps its undo point, as before.
     *
     * One more, for freshness (wpmcp-pro#225):
     *  - 'precondition': a callable returning null or a WP_Error, called
     *    once the object's mutation lock is held and before the snapshot.
     *    A WP_Error refuses the write (Post_Write_Refused) with nothing
     *    captured or written. A caller that checked an expected hash before
     *    the lock rechecks it here, so a WPMCP write that landed while this
     *    one waited for the lock is never overwritten.
     * @api pro
     */
    public static function run(array $context, callable $mutation, ?callable $verify = null): array
    {
        // A write that names no session records under its connection's own
        // session, so one chat's writes undo together (wpmcp-pro#597).
        if (is_string($context['session_id'] ?? null)) {
            $context['session_id'] = Session_Id::record_under($context['session_id']);
        }

        // Every WPMCP write of a post or option holds that object's mutation
        // lock from the edit-lock check to the end of any automatic recovery
        // (wpmcp-pro#225, Object_Lock), so a competing WPMCP write or undo
        // waits instead of interleaving. External writers take no part.
        $type = is_string($context['object_type'] ?? null) ? $context['object_type'] : '';
        $id   = $context['object_id'] ?? null;
        // A revision's id would change its parent, outside this undo point.
        Revision_Target::assert_target($type, $id);
        if (! Conflict_State::supports($type, $id) || ! (is_int($id) || is_string($id))) {
            return self::run_unlocked($context, $mutation, $verify);
        }

        return Object_Lock::hold([ [ $type, $id ] ], static fn (): array => self::run_unlocked($context, $mutation, $verify));
    }

    /**
     * run() without the object lock: the caller holds it, or the type has none.
     *
     * @param array<mixed> $context
     * @return array<string, mixed>
     */
    private static function run_unlocked(array $context, callable $mutation, ?callable $verify): array
    {
        // A published post, while the site edits those through a stage (wordpress-mcp#1907).
        Live_Post_Guard::assert_target($context['object_type'], $context['object_id']);
        // A post another user is editing is refused before anything is
        // captured or written (issue #452, Edit_Lock).
        $post_id = 'post' === $context['object_type'] && is_numeric($context['object_id']) ? (int) $context['object_id'] : 0;
        Edit_Lock::assert_writable($post_id);
        if (isset($context['precondition']) && is_callable($context['precondition'])) {
            $stale = ($context['precondition'])();
            if ($stale instanceof \WP_Error) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                throw new Post_Write_Refused($stale);
            }
        }

        $operation_id = $context['operation_id'] ?? wp_generate_uuid4();
        $op_id        = is_string($operation_id) ? $operation_id : '';
        $snapshot     = Snapshot::capture($context['object_type'], $context['object_id']);
        if (! empty($context['extra_snapshot_data']) && is_array($context['extra_snapshot_data'])) {
            $snapshot['data'] = array_merge($snapshot['data'], $context['extra_snapshot_data']);
        }
        Live_Post_Guard::assert_rows($snapshot);
        Snapshot_Store::save(
            $operation_id,
            $context['session_id'],
            $snapshot,
            $context['tool_name'],
            hash('sha256', wp_json_encode($context['args'] ?? [])),
            (string) ($context['object_ref'] ?? '')
        );
        // Noted only now that the snapshot is persisted: observers wrapping
        // the call (MCP\Request_Log rows, issue #134) link to this id as an
        // undo point, so it must never be advertised before it exists.
        Operation_Context::note($op_id, is_string($context['session_id'] ?? null) ? $context['session_id'] : '');
        Snapshot_Store::prune();

        // Terms the write creates as a side effect (wp_set_object_terms()
        // inserts a term for every name it does not find) are no part of the
        // object snapshot, so they are noted as they appear and added to the
        // undo point, which removes them again (issue #588, see
        // Term_Restore::remove_created()).
        $created_terms = [];
        $note_term     = static function ($term_id, $tt_id, $taxonomy) use (&$created_terms): void {
            unset($tt_id);
            $created_terms[] = ['term_id' => (int) $term_id, 'taxonomy' => (string) $taxonomy];
        };
        // The object's fingerprint before the write (wpmcp-pro#225).
        $before_fp = Conflict_State::fingerprint(is_string($context['object_type'] ?? null) ? $context['object_type'] : '', $context['object_id'] ?? null);
        $probe     = isset($context['state_probe']) && is_callable($context['state_probe']) ? $context['state_probe'] : null;
        $before    = null !== $probe ? $probe() : null;
        $in_flight = null !== $probe;
        if ($in_flight) {
            // A request that dies inside the write (a fatal error, the PHP
            // time limit) never reaches the catch below; the shutdown check
            // voids its undo point too when the write had not landed.
            register_shutdown_function(static function () use (&$in_flight, &$created_terms, $probe, $before, $operation_id): void {
                if ($in_flight) {
                    self::void_if_unchanged($operation_id, $probe, $before, $created_terms);
                }
            });
        }

        $object_type = is_string($context['object_type'] ?? null) ? $context['object_type'] : '';
        $object_id   = $context['object_id'] ?? null;

        add_action('created_term', $note_term, 10, 3);
        try {
            $mark   = Database_Failures::mark();
            $result = $mutation();
            Database_Failures::assert_written($mark, $object_type, $object_id);
            // What this write left, read at once: the after_hash a later
            // undo compares with, and the baseline automatic recovery checks
            // so it never restores over a write made after this one.
            $after       = Conflict_State::fingerprint($object_type, $object_id);
            $after_scope = Conflict_State::scope_now($op_id, $object_type, $object_id);
        } catch (\Throwable $e) {
            $in_flight = false;
            remove_action('created_term', $note_term, 10);
            if (null !== $probe) {
                self::void_if_unchanged($operation_id, $probe, $before, $created_terms);
            }
            // A write that failed part way keeps its undo point; it records
            // the state it left, so its recovery is conflict-checked too.
            if (null !== Snapshot_Store::id_for_operation($op_id)) {
                Conflict_State::record_after($op_id, $object_type, $object_id, null, $before_fp);
            }
            throw $e;
        } finally {
            $in_flight = false;
            remove_action('created_term', $note_term, 10);
            if ([] !== $created_terms && null !== Snapshot_Store::id_for_operation($operation_id)) {
                $snapshot['data'][ Term_Restore::CREATED_KEY ] = $created_terms;
                // The stored undo point may already carry its scope (a failed
                // write records it first), so that is kept.
                $stored = Snapshot_Store::get_by_operation($op_id);
                if (is_array($stored) && is_array($stored['snapshot'] ?? null) && null !== Conflict_State::scope($stored['snapshot'])) {
                    $stored_data                    = is_array($stored['snapshot']['data'] ?? null) ? $stored['snapshot']['data'] : [];
                    $data                           = is_array($snapshot['data']) ? $snapshot['data'] : [];
                    $data[ Conflict_State::SCOPE_KEY ] = $stored_data[ Conflict_State::SCOPE_KEY ];
                    $snapshot['data']               = $data;
                }
                Snapshot_Store::update_snapshot($operation_id, $snapshot, (string) ($context['object_ref'] ?? ''));
            }
        }
        if ($verify && ! $verify($result)) {
            // Something wrote the object after this write and before the
            // verify read (an external writer: WPMCP's own writers wait on
            // the lock). Restoring the snapshot now would destroy that
            // write, so recovery stands down and says so; the undo point is
            // kept with the state this write left (wpmcp-pro#225).
            if (null !== $after && Conflict_State::fingerprint($object_type, $object_id) !== $after) {
                Conflict_State::record_after($op_id, $object_type, $object_id, $after, $before_fp, $after_scope);
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Recovery_Conflict escapes its message.
                throw new Recovery_Conflict($op_id);
            }
            self::restore($snapshot);
            if (null !== $probe) {
                self::void_if_unchanged($operation_id, $probe, $before, $created_terms);
            }
            throw new Mutation_Failed('Verification failed; change rolled back.');
        }
        // The fingerprint this write left (wpmcp-pro#225): a later undo
        // compares it with the object then and refuses when they differ.
        Conflict_State::record_after($op_id, $object_type, $object_id, $after, $before_fp);
        Edit_Lock::note_written($post_id);
        return ['operation_id' => $operation_id, 'result' => $result];
    }

    /**
     * Drop the undo point of a write that failed without changing anything
     * (issue #728): the probed state reads as it did before the write and
     * the write created no terms on the side. The id is also withdrawn from
     * Operation_Context, so no request row links to an undo point that is
     * gone. Any doubt (the probe throws) keeps the undo point.
     *
     * @param array<int, array{term_id: int, taxonomy: string}> $created_terms
     */
    private static function void_if_unchanged(string $operation_id, callable $probe, $before, array $created_terms): void
    {
        if ([] !== $created_terms) {
            return;
        }
        try {
            $unchanged = $probe() === $before;
        } catch (\Throwable $e) {
            return;
        }
        if ($unchanged) {
            Snapshot_Store::delete_operation($operation_id);
            Operation_Context::forget($operation_id);
        }
    }

    /** @api pro */
    public static function restore(array $snapshot): void
    {
        Rollback_Service::apply_snapshot($snapshot);
    }
}
