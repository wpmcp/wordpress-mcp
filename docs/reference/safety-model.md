# WordPress AI agent safety model: snapshots, rollback and what cannot be undone

Moved from the repository README; the short overview is in [README.md](../../README.md) and the index of these pages in [docs/reference/README.md](README.md).

## How it works

Every snapshotted write routes through one orchestrator, `Safe_Mutation::run()`:

```
snapshot (before)  ->  apply the change  ->  verify  ->  ok?
     |                                          |         |
 stored in                              on failure:    return
 wp_wpmcp_snapshots                     auto-rollback   operation id
 (keyed by operation + session)         + raise error
```

1. **Snapshot.** Before each supported write, wpmcp captures the target's before-image (post content, title, status, and all meta) and stores it, compressed, in a dedicated table keyed by an operation id and the session id the agent passed with the write.
2. **Apply.** The tool performs its edit.
3. **Verify.** A lightweight check runs (for Gutenberg, the block markup must still parse). If it fails, the change is rolled back immediately and an error is raised.
4. **Rollback, on demand.** Undo a single operation, or unwind an agent's entire session back to its pre-session state, including purging any meta the agent added.

### Undo checks for later changes

Before restoring, an undo compares what it would restore with the state the operation left. Each undo point records its restoration footprint: the parts of the object its write changed (post columns, meta keys and term assignments, or for a shared option such as TablePress's table map, only the entries the write touched), with what the write left in each. A conflict means the undo would overwrite something someone changed: one of those parts changed since (a person, another plugin, or a later operation), the target was deleted, trashed or replaced, or a key the write set was deleted or emptied. Changes outside the footprint (an SEO field saved later, a stylesheet regenerated on a view, a table added beside the one undone) are no conflict, and the undo keeps them: it restores only the footprint. Caches and markers a plugin rebuilds on its own (generated CSS, Elementor's migration state) are never compared and never restored backward. Deleting one is itself a write, so the undo deletes only an explicit list of the restored post's own caches and markers whose owner regenerates them (for Elementor: the document's CSS and element caches, its global class usage flags, and its per-document prop type migration markers `_elementor_migrations_state_*` for `_elementor_data`, default styles and global class data, so Elementor 4.x migrates the restored layout again on its next load). It never touches another post's meta, an option (Elementor's site-wide migration state included), a key a filter adds, or an unlisted key a volatile prefix matches; those keep what they hold. Undo points recorded before footprints existed are compared against the whole object, as before.

- **`mode: strict` (the default).** Any conflict refuses the whole undo with `rollback_conflict`, and nothing changes.
- **`mode: non_conflicting`.** Restores only the objects without a conflict; the rest are listed in `skipped_conflicts`, the result carries `partial: true`, and their undo points stay live. It is never reported as a full restore.
- **`mode: force`.** Restores over the conflicts too, but never on the agent's word alone. The first call records a pending approval and refuses with `rollback_force_approval_required` and an `approval_id`; a WPMCP site manager approves it in wp-admin (a logged-in browser session with a nonce; no MCP or REST credential can reach that handler); the agent then repeats the call with the `approval_id`. The approval is bound to the site, user, MCP client, the operation or session, every conflicting object's current hash and every undo point applied; it is single use, expires after 10 minutes, and is refused if anything changed again since. The state being overwritten is saved and verified first as a `recovery_session`, which can itself be undone, and every step is audited. Automation that must force unattended needs the separate `wpmcp_force_rollback` capability, granted explicitly (no role has it, `manage_options` does not imply it). A read-only connection can never force.
- **`preview: true`.** Restores nothing and lists each object, its hashes and any conflict, so the agent or person can decide first.
- Objects with no fingerprint for their type are restored as before and reported as unchecked, never as conflict-free.

`rollback-operation` and `rollback-session` both take `mode`, `preview` and `approval_id`. An undo is also refused while another user holds the WordPress edit lock on a post it would restore, and it holds the mutation locks of every object it restores while it rechecks conflicts.

## Elementor writes

The safety contract every Elementor element tree write follows (add, update, move, remove, duplicate, batch, generate, templates and page settings; WPMCP Pro):

1. **Read, then write with the hash.** Every write requires `expected_hash`: the `data_hash` from `get-elementor-data` or from the previous write's response (`settings_hash` for page settings and Kit colours and typography from `get-global-settings`, `state_hash` from `list-global-classes` or `list-global-variables`). Without it the write is refused with `expected_hash_required`, naming the read tool; with a stale one it is refused with `stale_expected_hash` and nothing is written. Each successful write returns the next hash.
2. **Corrupt data is never replaced.** When the stored tree cannot be parsed, every write refuses with `elementor_data_corrupt` and points to the undo, revisions or a backup.
3. **Schema checks.** Widget settings are checked against the widget's live control schema (`get-widget-schema`, mode `summary` or `detailed`) before anything is written: bad option values, units or ranges and unknown new keys are refused with `invalid_settings`. Unknown keys the element already stores are kept, with a warning. `allow_unknown: true` stores new keys the schema does not describe.
4. **Partial updates keep what they do not name.** Settings merge into the element; `__globals__`, `__dynamic__` and map values (sliders, dimensions, links) merge per key, and `null` removes one key.
5. **Saved through Elementor and verified.** The tree is saved through Elementor's own document save, read back and compared with the intended tree. On a mismatch it is restored and the call fails with `mutation_failed`; if the restore itself cannot be confirmed, the call fails with `rollback_failed` and the operation id, never a false "rolled back".
6. **Locked.** A write holds the page's mutation lock from the edit-lock and hash checks through the write, the verify step and any recovery, and the hash is rechecked under the lock. A lock not granted in time refuses the write with `object_lock_timeout`, nothing changed.
7. **Snapshot first, conflict-checked undo**, as above.

**Concurrency, stated plainly.** WPMCP uses content-hash validation, per-object mutation locks, WordPress edit-lock checks and post-write verification to protect against stale AI edits. When WPMCP detects that a page has changed since the agent last read it, the mutation is refused and the agent is told to read the latest version. WPMCP serializes its own competing mutations; external writers, including other plugins and Elementor itself, may not take part in the same locking, so absolute cross-system concurrency protection cannot be guaranteed. When a write fails verification and the page was changed again by another writer after it, the snapshot is not restored over that change: the undo point is kept for a conflict-checked `rollback-operation`.

You can drive rollback from the AI (the `rollback-operation` and `rollback-session` tools) or from the **wpmcp** screen in wp-admin, which lists each recorded operation with one-click restore.

**Audit Log** in wp-admin has two tabs. *Mutations* lists agent writes with Restore. *Requests* is the MCP request outcome log: one row per tool call, reads included, with the calling client, ok or the error code, how long it took, and, when the call took a snapshot, a link straight to that operation's undo point in History. It is a capped ring buffer (200 rows by default, `wpmcp_request_log_cap`), and tool arguments are not recorded unless you switch on the `wpmcp_request_log_capture_args` option or filter, which still redacts secret-looking values and truncates long ones.

## What cannot be undone

Snapshots cover WordPress data: posts and their content, meta and terms, options, users, and the plugin data the integrations snapshot. Some changes fall outside that, and wpmcp tells you rather than claiming an undo it cannot do. Most of these are off by default, and each says so in its response (`recoverable: false`, `files_recoverable: false` or `reversible: false`):

- **Package updates and deletes.** `update-plugin`, `update-theme`, the core update in `manage-updates`, `delete-plugin` and `delete-theme` do not back up package files. Off by default, and each needs `confirm: true`.
- **Raw database row writes.** `update-rows` and `delete-rows` write a before-image to a capped audit log, not a restorable snapshot. Off by default.
- **A `.php` file undo whose site check cannot run.** File writes and deletes are undoable since [#602](https://github.com/wpmcp/wordpress-mcp/issues/602), but a `.php` restore is refused when the site check cannot run, and the response gives the backup path for a manual copy. File tools are off by default.
- **Other one-way actions.** Deleting a menu, importing content, the security incident tools (ending sessions, rotating salts), and other plugins' abilities run through the abilities bridge (`execute-site-ability`).
- **A restore itself.** There is no redo: a restore cannot itself be undone (a forced restore is the exception: what it overwrote is kept as a recovery session). Objects with no fingerprint for their type are restored without the conflict check (reported as unchecked), so a later change to one of them is overwritten. When the later change is your own next operation in the same session and still the latest change, it is undone too, and the response says so.
- **Snapshot history depth.** History keeps the last 20 operations by default, so older writes can no longer be undone (see [Known limitations](roadmap-and-limitations.md#known-limitations)).

Rollback bugs are tracked as open issues in this repo.
