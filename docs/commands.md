# Commands

Reference for the `wp undo` subcommands. 0.1.0, the first release, has all of them except `prune`, which is planned. The same text becomes the docblocks of the command class, so `wp help undo <subcommand>` shows it. Later additions are listed in [roadmap.md](roadmap.md).

Following the WP-CLI philosophy of "decisions, not options", `wp undo` has as few options as possible. Everything else uses WP-CLI's own parameters and conventions:

| WP-CLI feature | Used for |
| --- | --- |
| `--yes` | Skipping the confirmation of `revert`, `last` and `disable`. `disable` asks with `WP_CLI::confirm()`. `revert` and `last` ask with the same prompt themselves, because a declined or unanswered prompt there exits with 1, not with WP-CLI's usual 0 |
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
wp undo list [--limit=<number>] [--fields=<fields>] [--format=<format>]
```

Shows the 50 newest entries unless `--limit` asks for more or fewer; `--format=count` and `--format=ids` take every entry unless `--limit` is given. In the `table` format a command line longer than 60 characters is cut and ends with `...`; the other formats show it whole.

Default fields: `id`, `time`, `command`, `rows`, `status`. Also available: `user`, the system user who ran the command and, when one was set, the WordPress user ID. Formats: `table`, `csv`, `json`, `yaml`, `ids`, `count`.

Times are in UTC and end with `UTC`. Listing creates no entry.

| Status | Meaning |
| --- | --- |
| `recording` | The command is still running, or its process ended without closing the entry (Ctrl+C, a killed process, or on WP-CLI 3 a PHP fatal error in a terminal). Never restored. |
| `ready` | Complete: every row the command changed is recorded. `wp undo revert` or `wp undo last` can undo it. |
| `partial` | Something was not recorded; `wp undo show` lists the reasons. Never restored. |
| `undone` | Already undone. |

| Exit code | Meaning |
| --- | --- |
| 0 | The entries were listed |
| 1 | Error: refused on this site, or the journal tables are missing or could not be read |

## wp undo show

Shows what one entry changed. Per table: the rows updated, deleted and inserted. For the entry: its status, the writes that were excluded, and the reasons it is partial: `size_limit` (the entry reached 256 MB, PHP's memory limit came close, or a single row was too large to record), `limit` (`UPDATE` or `DELETE` with `LIMIT`), `rows_mismatch` (the database changed a different number of rows than were read before, a row the read found could not be read again by its key, or a row the command inserted or updated, and no recorded delete of the command removed, was gone when the command ended), `cron_changed_during_command`, `transaction` (a transaction may have been open: the command opened one, autocommit was off, or the transaction state became unknown; rows written while it may be open are not read), `bypass_command` (a `wp db` command that sends SQL past the recorder ran inside the recorded process), `no_primary_key` (a write to a table without a primary key), `trigger` (an `UPDATE`, `DELETE` or `INSERT` on a table with a trigger for that event; an `INSERT ... ON DUPLICATE KEY UPDATE` counts as both `INSERT` and `UPDATE`), `foreign_key` (an `UPDATE`, `DELETE` or `INSERT ... ON DUPLICATE KEY UPDATE` on a table that another table's foreign key points at with `CASCADE`, `SET NULL` or `SET DEFAULT` for that event), `sql_mode` and `charset` (the connection's SQL mode or character set does not allow the package to read statements safely; for `charset` also: the connection did not return text as `utf8mb4` when rows were read, before a write or at the end, or a table has a column in a character set that does not convert to Unicode and back unchanged), `other_connection` (a write sent through another database connection than WordPress's own, or `$wpdb->select()` switched to another database before a write or before the command ended), `recording_error` (a journal write or the recorder itself failed, or removing the rows dropped at the end deleted another number of journal rows than it named), `schema` (a schema change), or `unsupported_statement` (a statement the package cannot record row by row, or a table whose rows it cannot read exactly; README "What it cannot undo" lists the cases).

For an entry that still has status `recording`, the operations are provisional: whether a row counts as updated, deleted or inserted is decided when the entry closes. Such an entry can also list rows that the close drops: rows a statement read but left as they were, and rows the command inserted and deleted again.

```
wp undo show <id> [--format=<format>]
```

`<id>` can be `last`. Formats: `table`, `json`, `yaml`.

| Exit code | Meaning |
| --- | --- |
| 0 | The entry was shown |
| 1 | Error: no such entry, refused on this site, or the journal tables are missing or could not be read |

## wp undo revert

Undoes one entry. If any recorded row changed after the command, nothing is restored and the conflicting rows are listed.

Only an entry with status `ready` is undone. Before anything is written, `revert` checks that no later entry that is not undone changed the same rows, that every table uses InnoDB and still has the columns it had, with no trigger or cascading foreign key that the restore would fire, and that every recorded row is still as the command left it. The rows are then restored in one transaction, read back and compared with their recorded state before the transaction is committed. Any difference or error rolls everything back.

`--dry-run` runs every check, lists the rows that would be restored per table and writes nothing. Without `--yes`, the same summary is shown and the undo has to be confirmed; any answer but `y`, or no answer, changes nothing and exits with 1.

It refuses a connection that uses the SQL mode `NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`, `ORACLE` or `EMPTY_STRING_IS_NULL`, a character set the recorder does not accept, results in a character set other than `utf8mb4`, or a transaction isolation level other than `REPEATABLE-READ` or `SERIALIZABLE`, before anything is written.

An undo is not recorded and cannot itself be undone.

```
wp undo revert <id> [--dry-run] [--yes]
```

| Exit code | Meaning |
| --- | --- |
| 0 | Restored, or with `--dry-run`, every check passed |
| 1 | Error: entry not found or already undone, a refused site, connection or table, a journal table that does not match its definition, an entry whose journal rows do not match its row count, a row that did not match after the restore, PHP's memory limit too close to write a row back, a database error, or a declined or unanswered confirmation |
| 2 | Not restored because of conflicts, or because a later entry that is not undone changed the same rows |
| 3 | Not restored because the entry is partial or still has status `recording` |

Distinct exit codes let scripts tell "nothing happened because it was unsafe" apart from a failure.

## wp undo last

Same as `revert`, for the most recent entry. If that entry is not `ready`, nothing is restored and its id is named; `last` never skips to an older entry. When the most recent entry was already undone and an older entry is still `ready`, the error names that entry and the `wp undo revert <id>` command for it.

```
wp undo last [--dry-run] [--yes]
```

| Exit code | Meaning |
| --- | --- |
| 0 | Restored, or with `--dry-run`, every check passed |
| 1 | Error: no entry, the entry was already undone, a refused site, connection or table, a journal table that does not match its definition, an entry whose journal rows do not match its row count, a row that did not match after the restore, PHP's memory limit too close to write a row back, a database error, or a declined or unanswered confirmation |
| 2 | Not restored because of conflicts, or because a later entry that is not undone changed the same rows |
| 3 | Not restored because the entry is partial or still has status `recording` |

## wp undo prune

Not available yet; planned for a later version. Deletes entries from the journal. They can no longer be undone afterwards. Entries older than 30 days are deleted automatically.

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
| Not recorded | Transients (`_transient_*`, `_site_transient_*` in the options table), the package's own option `undo_command_enabled` and its journal tables, and every `wp undo` subcommand, an undo included |
