# Roadmap

The first version is deliberately small: it handles the statements WordPress itself produces most, refuses everything else clearly, and has almost no options. Each later release adds one thing and only after the previous one has been used on real sites.

## Spike (before 1.0.0)

Answer the remaining [open questions in design.md](design.md#open-questions) with throwaway code against MySQL 8.0 and MariaDB 10.6:

- a command that ends with `WP_CLI::error()` halfway still closes its entry
- `LIMIT` without `ORDER BY`
- whether excluding the `cron` option is safe
- overhead of the `query` filter on read-heavy commands

Outcome: design.md updated, questions closed or turned into documented limitations.

## 0.1.0: The first release

Everything listed under 1.0.0 below except `prune`: recording, `enable`, `disable`, `list`, `show`, `revert` and `last`. Until `prune` exists, entries go after 30 days, or all at once when the two journal tables are dropped. An undo is not recorded, so it cannot be undone.

## 1.0.0: The simple version

- Single sites only, MySQL and MariaDB.
- Recording after `wp undo enable`: single-table `UPDATE` and `DELETE`, single-row `INSERT` and single-row `INSERT ... ON DUPLICATE KEY UPDATE`. Everything else marks the entry partial.
- Transients are not recorded.
- Retention 30 days, size limit 256 MB per entry, both fixed.
- `enable`, `disable`, `list`, `show`, `revert`, `last`, `prune`.
- Any conflict stops the undo. Partial entries are shown, not restored.
- Restore in a transaction, verified afterwards, object cache flushed.
- `WP_CLI_UNDO=0` to skip one command.
- Tests and CI as in testing.md, on PHP 7.4 and 8.3 with MySQL 8.0 and MariaDB 10.6.

Release when the round trips for options, posts, users, terms and search-replace pass on both databases.

## Next

In rough order. Each item is added when someone needs it, not because it is on this list.

- `wp undo status`: recording on or off, journal size, and whether a database drop-in skips the `query` filter.
- `--conflicts=skip|overwrite` for `revert`.
- Restoring partial entries with `--partial`.
- Multisite.
- `REPLACE`, multi-row inserts, statements inside transactions a command rolls back.
- Notices when running `wp db query`, `wp db import`, `wp db reset`.
- Files: a copy of a plugin or theme folder before `plugin update`, `plugin delete`, `theme update` and `theme delete`, restored together with the database rows.
- Commands that bypass WordPress: copies of the tables `wp db query` writes to, a full export before `wp db import` and `wp db reset`, `SHOW CREATE TABLE` plus a copy before schema changes. Conflicts are checked per table with a checksum. These undos replace whole tables, so they are a separate mode with their own confirmation.
- Submission to the WP-CLI package index.

## Later, if there is demand

- SQLite support.
- `wp undo diff <id>`: a diff of text columns, for reviewing a search-replace.
- Filters to change the fixed values and the excluded writes.
- Targeted cache cleaning instead of `wp_cache_flush()`.
