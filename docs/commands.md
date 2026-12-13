# Commands

Reference for the `wp undo` subcommands in 1.0.0. The same text becomes the docblocks of the command class, so `wp help undo <subcommand>` shows it. Later additions are listed in [roadmap.md](roadmap.md).

Following the WP-CLI philosophy of "decisions, not options", 1.0.0 has as few options as possible. Everything else uses WP-CLI's own parameters and conventions:

| WP-CLI feature | Used for |
| --- | --- |
| `--yes` (via `WP_CLI::confirm()`) | Skipping the confirmation of `revert`, `last`, `prune` and `disable` |
| `--format`, `--fields` (via `WP_CLI\Formatter`) | Output of `list` and `show` |
| `--dry-run` | Previewing an undo, the same flag `search-replace` uses |
| `--quiet` | Hiding the "Recorded as undo entry" line |
| `--debug=undo` | Seeing why a statement was recorded, excluded or made the entry partial |
| `sensitive` arguments in a command's synopsis | Masking secrets in the stored command line, as WP-CLI 3 masks them in its own output, in addition to masking by name (see design.md "The journal") |
| `WP_CLI::halt()` exit codes | Telling scripts why an undo did not happen |

## wp undo enable

Turns recording on for the current site. Creates the journal tables and stores the setting in the site's database, so it applies to everyone who runs WP-CLI against this site with the package installed. Running it again is safe and recreates journal tables that are missing.

Refuses, and changes nothing, on multisite, on databases other than MySQL and MariaDB, such as SQLite, and when a table with a journal table's name exists but does not have the journal's structure. It never alters, renames or drops an existing table.

```
wp undo enable
```

| Exit code | Meaning |
| --- | --- |
| 0 | Recording is on, or was already on |
| 1 | Refused, or the journal tables could not be created or checked, or the setting could not be stored. The setting is left as it was |

## wp undo disable

Turns recording off for the current site. The journal tables and their entries are kept. While recording is off, old entries are not deleted; drop the two journal tables to remove them.

```
wp undo disable [--yes]
```

| Exit code | Meaning |
| --- | --- |
| 0 | Recording is off, or was already off |
| 1 | The setting could not be deleted; recording is still on |

## wp undo list

Lists entries, newest first.

```
wp undo list [--fields=<fields>] [--format=<format>]
```

Default fields: `id`, `time`, `command`, `rows`, `status`. Also available: `tables`, `user`. Formats: `table`, `csv`, `json`, `yaml`, `ids`, `count`.

| Status | Meaning |
| --- | --- |
| `recording` | The command is still running, or its process ended without closing the entry (Ctrl+C, a killed process, or on WP-CLI 3 a PHP fatal error in a terminal). Never restored. |
| `ready` | Complete: every row the command changed is recorded. Undoing it needs `wp undo revert`, which the development version does not have yet. |
| `partial` | Something was not recorded; `wp undo show` lists the reasons. Never restored in 1.0.0. |
| `undone` | Already undone. |
| `failed` | An undo ran, but a restored row did not match its recorded state afterwards. |

## wp undo show

Shows what one entry changed, per table: rows updated, deleted and inserted, writes that were excluded, and the reasons an entry is partial: `size_limit` (the entry reached 256 MB, PHP's memory limit came close, or a single row was too large to record), `limit` (`UPDATE` or `DELETE` with `LIMIT`), `rows_mismatch` (the database changed a different number of rows than were read before, a row the read found could not be read again by its key, or a row the command inserted or updated, and no recorded delete of the command removed, was gone when the command ended), `cron_changed_during_command`, `transaction` (a transaction may have been open: the command opened one, autocommit was off, or the transaction state became unknown; rows written while it may be open are not read), `parse_failure`, `bypass_command` (a `wp db` command that sends SQL past the recorder ran inside the recorded process), `no_primary_key` (a write to a table without a primary key), `trigger` (an `UPDATE`, `DELETE` or `INSERT` on a table with a trigger for that event; an `INSERT ... ON DUPLICATE KEY UPDATE` counts as both `INSERT` and `UPDATE`), `foreign_key` (an `UPDATE`, `DELETE` or `INSERT ... ON DUPLICATE KEY UPDATE` on a table that another table's foreign key points at with `CASCADE`, `SET NULL` or `SET DEFAULT` for that event), `sql_mode` and `charset` (the connection's SQL mode or character set does not allow the package to read statements safely; for `charset` also: the connection did not return text as `utf8mb4` when rows were read, before a write or at the end, or a table has a column in a character set that does not convert to Unicode and back unchanged), `other_connection` (a write sent through another database connection than WordPress's own, or `$wpdb->select()` switched to another database before a write or before the command ended), `recording_error` (a journal write or the recorder itself failed), `schema` (a schema change), or `unsupported_statement` (a statement the package cannot record row by row, or a table whose rows it cannot read exactly; README "What it cannot undo" lists the cases).

```
wp undo show <id> [--format=<format>]
```

`<id>` can be `last`.

## wp undo revert

Undoes one entry. If any recorded row changed after the command, nothing is restored and the conflicting rows are listed.

```
wp undo revert <id> [--dry-run] [--yes]
```

| Exit code | Meaning |
| --- | --- |
| 0 | Restored, or nothing to do with `--dry-run` |
| 1 | Error: entry not found, already undone, database error |
| 2 | Not restored because of conflicts |
| 3 | Not restored because the entry is partial or still has status `recording` |

Distinct exit codes let scripts tell "nothing happened because it was unsafe" apart from a failure.

## wp undo last

Same as `revert`, for the most recent entry. If that entry is not `ready`, nothing is restored and its id is named; `last` never skips to an older entry.

```
wp undo last [--dry-run] [--yes]
```

## wp undo prune

Deletes entries from the journal. They can no longer be undone afterwards. Entries older than 30 days are deleted automatically.

```
wp undo prune [<id>...] [--all] [--yes]
```

## Skipping one command

```bash
WP_CLI_UNDO=0 wp post delete 42 --force
```

## Fixed values

Decisions, not settings. If real use shows they are wrong, they change in a release.

| What | Value |
| --- | --- |
| Entries are kept for | 30 days |
| Size limit per entry | 256 MB of compressed rows |
| Not recorded | Transients (`_transient_*`, `_site_transient_*` in the options table), the package's own option `undo_command_enabled` and its journal tables, and the commands `wp undo enable` and `wp undo disable` |
