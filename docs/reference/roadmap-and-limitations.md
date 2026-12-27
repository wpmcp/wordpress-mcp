# WPMCP roadmap and known limitations

Moved from the repository README; the short overview is in [README.md](../../README.md) and the index of these pages in [docs/reference/README.md](README.md).

## Roadmap

- [ ] `preview-change` dry-run diffs before applying
- [ ] Visual before / after regression on edited pages
- [ ] Multi-site fleet management
- [ ] wp.org listing

## Known limitations

The conflict checks added in 2.4.1 for bookings, user memberships and subscriptions are tested against stand-ins for those paid plugins, not the plugins themselves. The checks inside ACF repeaters and flexible layouts are tested without ACF Pro. Undo points recorded before 2.4.1 for terms, users, comments, redirects, store, CRM and Amelia records can be compared only with later WPMCP changes, not with edits made by hand (see [Undo checks for later changes](safety-model.md#undo-checks-for-later-changes)).

Stage-first has two switches on WPMCP > Opt-in operations, both off by default.

- **Stage-first editing** covers Elementor edits. Other tools (`update-post`, `set-post-meta`, `add-scoped-css`, `restore-revision`) still write to a published page directly.
- **Stage-first for posts and pages** refuses every tool that would change a published, scheduled or trashed-while-live post or page: content, title, address, custom fields, terms, page CSS, status, trash and delete, called directly or through `call-tool`, `run-plan` or `call-rest`, and direct table writes (`insert-row`, `update-rows`, `delete-rows`) to its rows in the posts, postmeta and term relationships tables. The refusal says to edit a staged copy. A copy carries the title, content, excerpt, terms, custom fields and page CSS; the address, date, status and deletion are left to a person in wp-admin. Drafts, and a post the same call creates or publishes, are written directly, and undo still works.

With either switch the AI can publish the staged copy itself, so ask it to wait if you want to look first. The posts and pages switch does not cover:

- other post types (products, templates, custom post types)
- sticky posts, and the front page and reading settings
- a term, image, menu or template that a published page shows
- WP-CLI, PHP execution, file edits and backup restores
- plugins that keep page data in tables of their own; All in One SEO fields are refused, because a copy does not carry them

Publishing a copy whose page CSS changed records two undo points: `operation_id` for the page and `page_css_operation_id` for its CSS.

A site backup leaves out log files, and zip, gz, tar and sql files over 10 MB, inside a plugin or theme. The manifest counts the large ones and names the first 50, and a restore with files warns about them. On the same site the restore keeps the live copies; on another site, reinstall a plugin that needs them. Backups made before 2.5.0 have none of these files. `expected_hash` on `update-post` and `update-blocks` is optional and compares the content only, not the title or custom fields.

Snapshot history keeps the last 20 operations by default; raise it with the `wpmcp_snapshot_history_limit` filter (minimum 1). Pro keeps unlimited history while the licence is active. Pruning works on whole sessions: single writes in the `default` session are pruned one by one to the limit, but a named session (a bulk run such as a background optimize-media run, a product import or a multi-call database cleanup) is kept or dropped whole, never cut. A `run-plan` run records all its undo points under its own session (the `plan_run` id) and counts as one entry toward the limit however many writes it made, so one `rollback-session` with that id undoes the whole plan. The newest session and the newest session larger than the limit (the last bulk run) are always kept, so the table holds at most the limit plus those two sessions. A session that has been dropped makes `rollback-session` refuse with the reason rather than undo part of it. A post snapshot captures the full post row (including excerpt, parent, slug, dates and menu order), its meta, terms and, for a force-delete, its comments. Deleting media without `MEDIA_TRASH` backs up the attachment's files first, so rollback restores both the record and the file bytes ([#24](https://github.com/wpmcp/wordpress-mcp/issues/24)); a file that cannot be copied at delete time is left out of the backup. Details and mitigations are in the [design spec](../superpowers/specs/2026-07-12-wpmcp-mvp-design.md#known-limitations-mvp).
